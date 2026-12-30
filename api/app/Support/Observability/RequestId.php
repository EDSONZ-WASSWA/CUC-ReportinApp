<?php

namespace App\Support\Observability;

use Illuminate\Http\Request;

/**
 * L269.3: every request gets an id of its own, made by the server (a value the client sends is
 * never used). Every answer carries it as `X-Request-Id`, every log line and request line holds it,
 * and the app shows it as "Reference" so a user can quote it to support (L274.1).
 */
final class RequestId
{
    public const HEADER = 'X-Request-Id';

    public const ATTRIBUTE = 'cuc.request_id';

    /** 32 characters: digits and capitals without I, L, O and U, so it reads aloud without doubt. */
    public const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public const LENGTH = 12;

    /** The request's id, made the first time it is asked for. */
    public static function for(Request $request): string
    {
        $id = $request->attributes->get(self::ATTRIBUTE);
        if (is_string($id)) {
            return $id;
        }
        $id = self::make();
        $request->attributes->set(self::ATTRIBUTE, $id);

        return $id;
    }

    /** The id of the request being served, or null (a console command, a queued job). */
    public static function current(): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }
        $id = app('request')->attributes->get(self::ATTRIBUTE);

        return is_string($id) ? $id : null;
    }

    public static function make(): string
    {
        $out = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $out .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $out;
    }

    public static function valid(string $id): bool
    {
        return preg_match('/^['.self::ALPHABET.']{'.self::LENGTH.'}$/', $id) === 1;
    }
}
