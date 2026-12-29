<?php

namespace App\Services\Forms;

use App\Exceptions\AppException;
use App\Forms\DefinitionUpgrader;
use App\Forms\DefinitionValidator;
use App\Forms\FundExpansion;
use App\Forms\GivingMarker;
use App\Http\Controllers\Api\V1\ConfigController;
use App\Models\Department;
use App\Models\Form;
use App\Models\FormVersion;
use App\Support\ConferenceClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

/**
 * The builder's definition checks for the current conference (docs/form-definition-v2.md 10.1):
 * the structural checks a draft saves on (L143), the review and publish checks that block submit
 * for review and publish (strict plus the owner, L144; with the form, also the giving marker kept
 * against its published versions, L164), and the warnings that never block (L154).
 */
final class FormChecks
{
    /** @return list<string> the keys of the conference's departments and offices */
    public static function unitKeys(): array
    {
        return Department::query()->pluck('key')->all();
    }

    /** @return list<string> the enabled languages other than English */
    public static function locales(int $conferenceId): array
    {
        return array_values(array_diff(ConfigController::languages($conferenceId)['enabled'], ['en']));
    }

    /** @return list<array<string, mixed>> what blocks a save (L143) */
    public static function structural(array $definition): array
    {
        return DefinitionValidator::structural(DefinitionUpgrader::toV2($definition));
    }

    /**
     * What blocks submit for review and publish. Given the form, the draft is also held to the
     * giving marker of its published versions (L164).
     *
     * @return list<array<string, mixed>>
     */
    public static function errors(array $definition, ?Form $form = null): array
    {
        // Phase 11 (L302.5): a draft with `columns_from` / `rows_from` is checked as it will be published.
        $v2 = FundExpansion::expand(DefinitionUpgrader::toV2($definition));

        return [
            ...DefinitionValidator::review($v2, self::unitKeys()),
            ...($form ? self::givingMarker($form, $v2) : []),
        ];
    }

    /** @return list<array<string, mixed>> every issue the builder shows: errors, then warnings */
    public static function all(array $definition, int $conferenceId, ?Form $form = null): array
    {
        $v2 = FundExpansion::expand(DefinitionUpgrader::toV2($definition), $conferenceId);

        return [
            ...self::errors($v2, $form),
            ...DefinitionValidator::warnings($v2, self::locales($conferenceId)),
        ];
    }

    /**
     * L164 (D2): `giving_marker_removed` for a section of the draft that keeps an element of a
     * giving section of any published version of the form but has lost the marker.
     *
     * @return list<array<string, mixed>>
     */
    public static function givingMarker(Form $form, array $definition): array
    {
        $published = FormVersion::query()->where('form_id', $form->id)->whereNotNull('published_at')
            ->get(['id', 'definition'])
            ->map(fn (FormVersion $v) => DefinitionUpgrader::toV2(is_array($v->definition) ? $v->definition : []))
            ->all();

        return GivingMarker::removed($published, DefinitionUpgrader::toV2($definition));
    }

    /**
     * L213.1, L215.1: a display name lists one form only, today and later. The other form of the
     * conference that already lists, or will list, under the definition's listing name (its
     * `display_name`, else its title), ignoring case, spacing and Unicode composition; null when the
     * name is free. See otherListingNames() for the names each other form holds.
     */
    public static function displayNameOwner(array $definition, ?Form $self = null): ?Form
    {
        $wanted = self::listingKey(self::listingName($definition));
        if ($wanted === null) {
            return null;
        }

        $forms = Form::query()->when($self?->id, fn ($q, $id) => $q->whereKeyNot($id))
            ->orderBy('id')->get(['id', 'key', 'name', 'display_name', 'conference_id']);
        if ($forms->isEmpty()) {
            return null;
        }
        $names = self::otherListingNames($forms);

        return $forms->first(fn (Form $f) => isset($names[$f->id][$wanted]));
    }

    /** 422 `display_name_taken` naming the other form, when the definition's listing name is another form's. */
    public static function assertDisplayNameFree(array $definition, ?Form $self = null): void
    {
        $other = self::displayNameOwner($definition, $self);
        if ($other !== null) {
            $field = self::listingKey($definition['display_name'] ?? null) !== null ? 'display_name' : 'title';
            throw new AppException(422, 'display_name_taken', details: ['field' => $field, 'form_key' => $other->key]);
        }
    }

    /** A definition's listing name: its `display_name` when not blank, else its title (English). */
    private static function listingName(array $definition): ?string
    {
        if (self::listingKey($definition['display_name'] ?? null) !== null) {
            return $definition['display_name'];
        }
        $title = $definition['title'] ?? null;

        return is_array($title) ? (is_string($title['en'] ?? null) ? $title['en'] : null) : (is_string($title) ? $title : null);
    }

    /**
     * L215.1: the listing names (compared form) each form holds now or later: the form row's own once
     * it has a published version, the version governing today, every published version that applies
     * after today and the version in review. A form with a draft only holds none yet.
     *
     * @param  Collection<int, Form>  $forms
     * @return array<int, array<string, true>> form id => listing key => true
     */
    private static function otherListingNames(Collection $forms): array
    {
        $versions = FormVersion::query()->whereIn('form_id', $forms->pluck('id'))
            ->where(fn ($q) => $q->whereNotNull('published_at')->orWhere('state', FormVersion::STATE_IN_REVIEW))
            ->select(['id', 'form_id', 'version', 'state', 'published_at', 'applies_from'])
            // Only the two names, not the whole definition (JSON null and absent both read as null).
            ->selectRaw("json_extract(definition, '$.display_name') as dn_json, json_extract(definition, '$.title') as title_json")
            ->orderBy('version')->get()->groupBy('form_id');

        $names = [];
        foreach ($forms as $form) {
            $own = $versions->get($form->id, collect());
            $published = $own->filter(fn (FormVersion $v) => $v->published_at !== null)->values();
            $held = $own->filter(fn (FormVersion $v) => $v->published_at === null && $v->state === FormVersion::STATE_IN_REVIEW);
            if ($published->isNotEmpty()) {
                $names[$form->id][(string) self::listingKey($form->displayName())] = true;
                $today = ConferenceClock::today((int) $form->conference_id);
                $governing = $published->filter(fn (FormVersion $v) => Form::appliesFrom($v) <= $today)->last() ?? $published->first();
                $later = $published->filter(fn (FormVersion $v) => Form::appliesFrom($v) > $today);
                $held = $held->push($governing)->merge($later);
            }
            foreach ($held as $version) {
                $key = self::listingKey(self::listingName([
                    'display_name' => json_decode((string) $version->getAttribute('dn_json'), true),
                    'title' => json_decode((string) $version->getAttribute('title_json'), true),
                ]));
                if ($key !== null) {
                    $names[$form->id][$key] = true;
                }
            }
            unset($names[$form->id]['']);
        }

        return $names;
    }

    /**
     * A listing name as compared: Unicode NFC, trimmed, inner spaces as one, lower case; null when
     * blank or not text.
     */
    private static function listingKey(mixed $name): ?string
    {
        if (! is_string($name)) {
            return null;
        }
        if (class_exists(\Normalizer::class)) {
            $name = \Normalizer::normalize($name, \Normalizer::FORM_C) ?: $name;
        }
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        return $name === '' ? null : mb_strtolower($name);
    }

    /** The 422 `definition_invalid` answer (errors only, so older clients keep working). */
    public static function invalid(array $issues): JsonResponse
    {
        return response()->json(['error' => [
            'code' => 'definition_invalid', 'message' => __('cuc.errors.definition_invalid'), 'details' => array_values($issues),
        ]], 422);
    }
}
