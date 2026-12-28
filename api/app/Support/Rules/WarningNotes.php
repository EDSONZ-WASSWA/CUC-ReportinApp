<?php

namespace App\Support\Rules;

use Illuminate\Validation\ValidationException;

/**
 * L191, L193: `warning_notes` is an object of warning id => note, each note null or a string of at
 * most 2000 characters. Warning ids may hold dots (`zero_not_allowed.main.members`), which a
 * `warning_notes.*` rule cannot address, so the notes are checked here. A failure is a 422
 * `validation_failed` naming `warning_notes.<id>`.
 */
final class WarningNotes
{
    public const MAX = 2000;

    /**
     * @return array<string, string|null> the notes as sent (absent or null is none)
     *
     * @throws ValidationException
     */
    public static function from(mixed $notes): array
    {
        if ($notes === null) {
            return [];
        }
        if (! is_array($notes)) {
            throw ValidationException::withMessages(['warning_notes' => 'The warning notes must be an object of notes by warning.']);
        }
        foreach ($notes as $id => $note) {
            if ($note !== null && ! is_string($note)) {
                throw ValidationException::withMessages(['warning_notes.'.$id => 'A warning note must be text.']);
            }
            if (is_string($note) && mb_strlen($note) > self::MAX) {
                throw ValidationException::withMessages(['warning_notes.'.$id => 'A warning note may not be longer than '.self::MAX.' characters.']);
            }
        }

        return $notes;
    }
}
