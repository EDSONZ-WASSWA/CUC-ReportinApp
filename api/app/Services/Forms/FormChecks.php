<?php

namespace App\Services\Forms;

use App\Forms\DefinitionUpgrader;
use App\Forms\DefinitionValidator;
use App\Forms\GivingMarker;
use App\Http\Controllers\Api\V1\ConfigController;
use App\Models\Department;
use App\Models\Form;
use App\Models\FormVersion;
use Illuminate\Http\JsonResponse;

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
        $v2 = DefinitionUpgrader::toV2($definition);

        return [
            ...DefinitionValidator::review($v2, self::unitKeys()),
            ...($form ? self::givingMarker($form, $v2) : []),
        ];
    }

    /** @return list<array<string, mixed>> every issue the builder shows: errors, then warnings */
    public static function all(array $definition, int $conferenceId, ?Form $form = null): array
    {
        $v2 = DefinitionUpgrader::toV2($definition);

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

    /** The 422 `definition_invalid` answer (errors only, so older clients keep working). */
    public static function invalid(array $issues): JsonResponse
    {
        return response()->json(['error' => [
            'code' => 'definition_invalid', 'message' => __('cuc.errors.definition_invalid'), 'details' => array_values($issues),
        ]], 422);
    }
}
