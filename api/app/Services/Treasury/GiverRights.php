<?php

namespace App\Services\Treasury;

use App\Exceptions\AppException;
use App\Models\Church;
use App\Models\Giver;
use App\Models\GiverMergeProposal;
use App\Models\GiverRightsRequest;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\GivingAccess;
use App\Services\NotificationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A giver's access or correction request (D47, L303.6, B1). The IT admin logs it with the name as
 * the requester gave it and never sees the giver's record; a pastor, an associate or an officer
 * who reads the church's giving matches it to the list and carries it out.
 */
final class GiverRights
{
    public static function log(User $actor, array $data): GiverRightsRequest
    {
        $church = Church::query()->findOrFail((int) $data['church_id']);
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $data['giver_name']));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            throw AppException::invalid('validation_failed', 'giver_name');
        }

        return DB::transaction(function () use ($actor, $church, $data, $name) {
            $request = GiverRightsRequest::query()->create([
                'conference_id' => $church->conference_id, 'church_id' => $church->id, 'type' => $data['type'],
                'giver_name' => $name, 'details' => self::text($data['details'] ?? null, 2000),
                'status' => GiverRightsRequest::OPEN, 'logged_by' => $actor->id,
            ]);
            AuditLogger::record('giver_rights.log', $church->conference_id, $actor->id, 'giver_rights_request', $request->id, [
                'church_id' => $church->id, 'type' => $request->type,
            ]);
            NotificationService::notify(GiverMerges::pastors($church), $church->conference_id, 'giver_rights_request', [
                'church' => $church->name, 'type' => __('cuc.treasury.type_'.$request->type),
            ], ['church_id' => $church->id, 'giver_rights_request_id' => $request->id]);

            return $request;
        });
    }

    /** The IT admin's list: as logged, never the giver's record. */
    public static function logged(int $conferenceId, ?string $status): Collection
    {
        return GiverRightsRequest::query()->with(['church', 'logger:id,name', 'handler:id,name'])
            ->where('conference_id', $conferenceId)->when($status, fn ($q) => $q->where('status', $status))
            ->latest('id')->limit(200)->get();
    }

    /** The requests for churches the caller reads giving of (B1). */
    public static function toCarryOut(User $user, ?string $status): Collection
    {
        return GiverRightsRequest::query()->with(['church', 'logger:id,name', 'handler:id,name'])
            ->when($status, fn ($q) => $q->where('status', $status))
            ->latest('id')->limit(200)->get()
            ->filter(fn (GiverRightsRequest $r) => $r->church !== null && TreasuryAccess::readsGiving($user, $r->church))->values();
    }

    public static function match(User $actor, GiverRightsRequest $request, int $giverId): GiverRightsRequest
    {
        self::carriesOut($actor, $request);
        self::open($request);
        $giver = Giver::query()->where('church_id', $request->church_id)->whereKey($giverId)->first()
            ?? throw AppException::invalid('giver_not_in_church', 'giver_id');
        $request->forceFill(['giver_id' => $giver->keptId()])->save();
        AuditLogger::record('giver_rights.match', $request->conference_id, $actor->id, 'giver_rights_request', $request->id, [
            'church_id' => $request->church_id, 'giver_id' => $request->giver_id,
        ]);

        return $request->refresh();
    }

    /** The access copy (L303.6): the list entry, the merges and every cash-book row. */
    public static function export(User $actor, GiverRightsRequest $request, string $format): array
    {
        self::carriesOut($actor, $request);
        if ($request->type !== 'access' || $request->giver_id === null) {
            throw AppException::invalid('validation_failed', 'giver_id');
        }
        $giver = Giver::query()->withTrashed()->with(['adder:id,name', 'mergedInto:id,name'])->findOrFail($request->giver_id);
        $church = Church::query()->withTrashed()->findOrFail($request->church_id);
        $rows = GiverRows::rowsOf($giver);
        $merges = GiverMergeProposal::query()->with(['keep', 'merge'])
            ->where(fn ($q) => $q->whereIn('keep_giver_id', GiverRows::idsOf($giver))->orWhereIn('merge_giver_id', GiverRows::idsOf($giver)))
            ->orderBy('id')->get();

        GivingAccess::shown();
        AuditLogger::record('giving.view', $request->conference_id, $actor->id, 'church', $church->id, [
            'context' => 'rights_export', 'giver_rights_request_id' => $request->id, 'rows' => count($rows),
        ]);
        AuditLogger::record('giver_rights.export', $request->conference_id, $actor->id, 'giver_rights_request', $request->id, [
            'church_id' => $church->id, 'format' => $format, 'rows' => count($rows),
        ]);

        $t = fn (string $k, array $r = []) => __('cuc.treasury.'.$k, $r);
        $labels = [];
        foreach ($rows as $row) {
            $labels += $row['labels'];
        }
        $rowTable = [
            'caption' => $t('rows'),
            'head' => array_merge([$t('sabbath'), $t('reference'), $t('receipt'), $t('name')], array_values($labels)),
            'align' => array_merge(array_fill(0, 4, 'left'), array_fill(0, count($labels), 'right')),
            'rows' => array_map(fn ($row) => array_merge(
                [(string) $row['sabbath'], (string) $row['reference_no'], (string) ($row['receipt_no'] ?? ''), $row['name']],
                array_map(fn ($key) => isset($row['amounts'][$key]) ? TreasuryDocument::money($row['amounts'][$key]) : '', array_keys($labels)),
            ), $rows),
            'empty' => $t('none'),
        ];

        return TreasuryDocument::make((int) $request->conference_id, $t('rights_export_title'), [
            $t('request_line', ['id' => $request->id, 'type' => $t('type_'.$request->type), 'date' => $request->created_at?->format('j M Y')]),
            $t('church_line', ['church' => $church->name]),
        ], [
            [
                'caption' => $t('list_entry'),
                'head' => [$t('name'), $t('gender'), $t('notice_version'), $t('informed_at'), $t('added'), $t('merged_into')],
                'rows' => [[
                    (string) $giver->name, (string) $giver->gender, (string) $giver->notice_version,
                    (string) $giver->informed_at?->format('j M Y'), (string) $giver->created_at?->format('j M Y'),
                    (string) ($giver->mergedInto?->name ?? ''),
                ]],
            ],
            [
                'caption' => $t('merges'),
                'head' => [$t('name'), $t('merged_into'), $t('status')],
                'rows' => $merges->map(fn (GiverMergeProposal $m) => [(string) $m->merge?->name, (string) $m->keep?->name, (string) $m->status])->all(),
                'empty' => $t('none'),
            ],
            $rowTable,
        ], 'landscape');
    }

    public static function correct(User $actor, GiverRightsRequest $request, array $data): Giver
    {
        self::carriesOut($actor, $request);
        self::open($request);
        if ($request->type !== 'correction' || $request->giver_id === null) {
            throw AppException::invalid('validation_failed', 'giver_id');
        }
        $giver = Giver::query()->findOrFail($request->giver_id);
        GivingAccess::shown();

        return Givers::update($actor, $giver, $data, 'rights_request');
    }

    public static function close(User $actor, GiverRightsRequest $request, string $outcome, string $note): GiverRightsRequest
    {
        self::carriesOut($actor, $request);
        self::open($request);
        $request->forceFill([
            'status' => $outcome, 'handled_by' => $actor->id, 'handled_at' => now(), 'outcome_note' => self::text($note, 1000),
        ])->save();
        AuditLogger::record('giver_rights.close', $request->conference_id, $actor->id, 'giver_rights_request', $request->id, [
            'church_id' => $request->church_id, 'outcome' => $outcome,
        ]);
        NotificationService::notify([$request->logged_by], $request->conference_id, 'giver_rights_request_closed', [
            'church' => $request->church?->name, 'outcome' => $outcome,
        ], ['giver_rights_request_id' => $request->id]);

        return $request->refresh();
    }

    /** @return array<string, mixed> */
    public static function present(GiverRightsRequest $r, bool $withGiver): array
    {
        return [
            'id' => $r->id,
            'type' => $r->type,
            'church' => $r->church ? ['id' => $r->church->id, 'name' => $r->church->name] : null,
            'giver_name' => $r->giver_name,
            'details' => $r->details,
            'status' => $r->status,
            'logged_by' => $r->logger ? ['id' => $r->logger->id, 'name' => $r->logger->name] : null,
            'logged_at' => $r->created_at?->toIso8601String(),
            'giver_id' => $withGiver ? $r->giver_id : null,
            'handled_by' => $r->handler ? ['id' => $r->handler->id, 'name' => $r->handler->name] : null,
            'handled_at' => $r->handled_at?->toIso8601String(),
            'outcome_note' => $r->outcome_note,
        ];
    }

    private static function carriesOut(User $actor, GiverRightsRequest $request): void
    {
        $church = $request->church;
        if ($church === null || ! $actor->hasPermissionTo('givers.rights.carry_out') || ! TreasuryAccess::readsGiving($actor, $church)) {
            throw AppException::notFound();
        }
    }

    private static function open(GiverRightsRequest $request): void
    {
        if ($request->status !== GiverRightsRequest::OPEN) {
            throw AppException::conflict('rights_request_closed');
        }
    }

    private static function text(?string $text, int $max): ?string
    {
        $text = $text === null ? null : trim($text);

        return $text === null || $text === '' ? null : mb_substr($text, 0, $max);
    }
}
