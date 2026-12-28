<?php

namespace App\Services\Forms;

use App\Exceptions\AppException;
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

    /**
     * L213.1: a display name lists one form only. The other form of the conference already listed
     * under the definition's `display_name` (its display name, else its title), ignoring case and
     * spacing; null when the name is free, or when the definition sets none (it lists under its title).
     */
    public static function displayNameOwner(array $definition, ?Form $self = null): ?Form
    {
        $wanted = self::listingKey($definition['display_name'] ?? null);
        if ($wanted === null) {
            return null;
        }

        return Form::query()->when($self?->id, fn ($q, $id) => $q->whereKeyNot($id))
            ->get(['id', 'key', 'name', 'display_name'])
            ->first(fn (Form $f) => self::listingKey($f->displayName()) === $wanted);
    }

    /** 422 `display_name_taken` naming the other form, when the definition's display name lists another form. */
    public static function assertDisplayNameFree(array $definition, ?Form $self = null): void
    {
        $other = self::displayNameOwner($definition, $self);
        if ($other !== null) {
            throw new AppException(422, 'display_name_taken', details: ['field' => 'display_name', 'form_key' => $other->key]);
        }
    }

    /** A listing name as compared: trimmed, inner spaces as one, lower case; null when blank or not text. */
    private static function listingKey(mixed $name): ?string
    {
        if (! is_string($name)) {
            return null;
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
