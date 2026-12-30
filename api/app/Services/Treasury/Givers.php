<?php

namespace App\Services\Treasury;

use App\Exceptions\AppException;
use App\Models\AuditLog;
use App\Models\Church;
use App\Models\Giver;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\GivingAccess;
use App\Support\Settings\Registry;
use App\Support\Settings\Settings;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A church's givers list (L303, D32, D93, D47). Name and gender only; the notice version the giver
 * was told and when they agreed. Every list read is audited `givers.view`; the type-ahead once per
 * person, church and hour. Names and amounts never enter the audit log.
 */
final class Givers
{
    /** Type-ahead and similar names return at most this many. */
    public const SUGGESTIONS = 10;

    public static function noticeVersion(int $conferenceId): int
    {
        return max(1, (int) Settings::instance()->get('privacy.giver_notice_version', $conferenceId));
    }

    /** @return array{version: int, text: string, locale: string, placeholder: bool} */
    public static function notice(int $conferenceId, string $locale): array
    {
        $texts = (array) Settings::instance()->get('privacy.giver_notice', $conferenceId);
        $en = (string) ($texts['en'] ?? Registry::GIVER_NOTICE);
        $shown = is_string($texts[$locale] ?? null) && $texts[$locale] !== '' ? $locale : 'en';

        return [
            'version' => self::noticeVersion($conferenceId),
            'text' => $shown === 'en' ? $en : (string) $texts[$shown],
            'locale' => $shown,
            'placeholder' => $en === Registry::GIVER_NOTICE,
        ];
    }

    /** The list, by name (L303.3). */
    public static function list(Church $church, bool $includeMerged, int $perPage): LengthAwarePaginator
    {
        return Giver::query()->where('church_id', $church->id)
            ->when(! $includeMerged, fn ($q) => $q->whereNull('merged_into_id'))
            ->with(['adder:id,name', 'mergedInto:id,name'])
            ->orderBy('name_normalised')->orderBy('id')
            ->paginate($perPage);
    }

    /**
     * The type-ahead (L303.2): every word typed appears in the normalised name; names that start
     * with the first word come first. Merged and anonymised givers are left out.
     *
     * @return Collection<int, Giver>
     */
    public static function search(Church $church, string $q): Collection
    {
        $words = array_values(array_filter(explode(' ', Giver::normalise($q))));
        if ($words === []) {
            return collect();
        }
        $query = self::pickable($church);
        foreach ($words as $word) {
            $query->where('name_normalised', 'like', '%'.addcslashes($word, '%_\\').'%');
        }

        return $query->orderByRaw('CASE WHEN name_normalised LIKE ? THEN 0 ELSE 1 END', [addcslashes($words[0], '%_\\').'%'])
            ->orderBy('name_normalised')->limit(self::SUGGESTIONS)->get();
    }

    /**
     * "New giver" first lists similar names (L303.2, as the phase 3 sample's similarNames): the same
     * normalised name, or a Levenshtein distance of at most 2 (1 for names under 4 characters).
     *
     * @return Collection<int, Giver>
     */
    public static function similar(Church $church, string $name, ?int $exceptId = null): Collection
    {
        $needle = Giver::normalise($name);
        if ($needle === '') {
            return collect();
        }
        $limit = mb_strlen($needle) >= 4 ? 2 : 1;
        $out = [];
        foreach (self::pickable($church)->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->get() as $giver) {
            $candidate = (string) $giver->name_normalised;
            $distance = $candidate === $needle ? 0 : levenshtein($needle, $candidate);
            // Same words in another order ("Sarah Nakato" for "Nakato Sarah") count as the same name.
            if ($distance > $limit && self::sortedWords($candidate) === self::sortedWords($needle)) {
                $distance = 0;
            }
            if ($distance <= $limit) {
                $out[] = [$distance, $candidate, $giver];
            }
        }
        usort($out, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return collect(array_slice(array_column($out, 2), 0, self::SUGGESTIONS));
    }

    /**
     * A new giver (L303.2, D47): told the notice of the current version and agreed.
     *
     * @param  array{name: string, gender: string, notice_version: int, informed: bool, similar_seen?: bool}  $data
     */
    public static function create(User $actor, Church $church, array $data): Giver
    {
        if (($data['informed'] ?? false) !== true) {
            throw AppException::invalid('consent_required', 'informed');
        }
        $version = self::noticeVersion((int) $church->conference_id);
        if ((int) $data['notice_version'] !== $version) {
            throw new AppException(409, 'notice_outdated', [], details: ['version' => $version]);
        }
        $name = self::cleanName($data['name']);
        $similar = self::similar($church, $name);
        if ($similar->isNotEmpty() && ($data['similar_seen'] ?? false) !== true) {
            throw new AppException(409, 'similar_givers', [], details: ['similar' => $similar->map(fn (Giver $g) => self::present($g))->values()->all()]);
        }

        $shown = $similar->count();

        return DB::transaction(function () use ($actor, $church, $name, $data, $version, $shown) {
            $giver = Giver::query()->create([
                'conference_id' => $church->conference_id, 'church_id' => $church->id,
                'name' => $name, 'name_normalised' => Giver::normalise($name), 'gender' => $data['gender'],
                'notice_version' => $version, 'informed_at' => now(), 'added_by' => $actor->id,
            ]);
            AuditLogger::record('giver.create', $church->conference_id, $actor->id, 'giver', $giver->id, [
                'church_id' => $church->id, 'notice_version' => $version, 'similar_shown' => $shown,
            ]);

            return $giver->load(['adder:id,name']);
        });
    }

    /**
     * A correction of the list entry (L303.2, L303.6). Sent reports keep the name they were sent
     * with: the cash book stores the name with each row (L302.5).
     *
     * @param  array{name?: string, gender?: string}  $data
     */
    public static function update(User $actor, Giver $giver, array $data, string $via = 'list'): Giver
    {
        if ($giver->merged_into_id !== null) {
            throw AppException::conflict('giver_merged');
        }
        if ($giver->anonymised_at !== null) {
            throw AppException::conflict('giver_anonymised');
        }
        $changes = [];
        if (array_key_exists('name', $data)) {
            $name = self::cleanName((string) $data['name']);
            if ($name !== $giver->name) {
                $changes['name'] = $name;
                $changes['name_normalised'] = Giver::normalise($name);
            }
        }
        if (array_key_exists('gender', $data) && $data['gender'] !== $giver->gender) {
            $changes['gender'] = $data['gender'];
        }
        if ($changes !== []) {
            $giver->forceFill($changes)->save();
            AuditLogger::record('giver.update', $giver->conference_id, $actor->id, 'giver', $giver->id, [
                'church_id' => $giver->church_id, 'fields' => array_values(array_diff(array_keys($changes), ['name_normalised'])), 'via' => $via,
            ]);
        }

        return $giver->refresh()->load(['adder:id,name', 'mergedInto:id,name']);
    }

    /** @return array<string, mixed> */
    public static function present(Giver $g): array
    {
        return [
            'id' => $g->id,
            'church_id' => $g->church_id,
            'name' => $g->name,
            'gender' => $g->gender,
            'notice_version' => $g->notice_version,
            'informed_at' => $g->informed_at?->toIso8601String(),
            'added_by' => $g->relationLoaded('adder') && $g->adder ? ['id' => $g->adder->id, 'name' => $g->adder->name] : null,
            'merged_into' => $g->merged_into_id === null ? null
                : ['id' => $g->merged_into_id, 'name' => $g->relationLoaded('mergedInto') ? $g->mergedInto?->name : null],
            'anonymised' => $g->anonymised_at !== null,
            'created_at' => $g->created_at?->toIso8601String(),
        ];
    }

    /**
     * One `givers.view` entry per read (L303.3): ids and a count, never a name. A type-ahead is
     * written once per person, church and hour, so a typing treasurer leaves one row.
     */
    public static function auditView(User $user, Church $church, string $context, int $rows, ?int $giverId = null): void
    {
        GivingAccess::shown();
        // Once an hour per person and church for the type-ahead and the merge proposals (L315.5.1).
        if (in_array($context, ['search', 'merges'], true)) {
            $seen = AuditLog::query()->where('conference_id', $church->conference_id)->where('action', 'givers.view')
                ->where('user_id', $user->id)->where('subject_type', 'church')->where('subject_id', (string) $church->id)
                ->where('meta->context', $context)->where('created_at', '>=', now()->subHour())->exists();
            if ($seen) {
                return;
            }
        }
        AuditLogger::record('givers.view', $church->conference_id, $user->id, 'church', $church->id,
            array_filter(['context' => $context, 'rows' => $rows, 'giver_id' => $giverId], fn ($v) => $v !== null));
    }

    private static function pickable(Church $church): Builder
    {
        return Giver::query()->where('church_id', $church->id)->whereNull('merged_into_id')->whereNull('anonymised_at');
    }

    private static function cleanName(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120 || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            throw AppException::invalid('validation_failed', 'name');
        }

        return $name;
    }

    private static function sortedWords(string $normalised): string
    {
        $words = explode(' ', $normalised);
        sort($words);

        return implode(' ', $words);
    }
}
