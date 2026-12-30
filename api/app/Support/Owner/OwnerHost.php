<?php

namespace App\Support\Owner;

use Illuminate\Http\Request;

/**
 * L266.1: the owner portal lives on its own host (`OWNER_PORTAL_HOST`). Empty: there is no portal,
 * and no portal route is registered at all.
 */
final class OwnerHost
{
    public static function host(): string
    {
        return (string) config('cuc.owner_portal.host', '');
    }

    public static function configured(): bool
    {
        return self::host() !== '';
    }

    /** Is the request for the owner host? Never true when no host is configured. */
    public static function matches(Request $request): bool
    {
        return self::configured() && strtolower($request->getHost()) === self::host();
    }
}
