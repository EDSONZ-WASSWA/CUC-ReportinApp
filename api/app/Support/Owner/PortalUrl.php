<?php

namespace App\Support\Owner;

/** The owner portal's address for an alert's button, or null when there is no portal. */
final class PortalUrl
{
    public static function to(string $path = '/'): ?string
    {
        return OwnerHost::configured() ? 'https://'.OwnerHost::host().'/'.ltrim($path, '/') : null;
    }
}
