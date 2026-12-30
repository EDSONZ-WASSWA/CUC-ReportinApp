<?php

namespace App\Support\Owner;

/** The portal's pages in the menu, in order (L266 to L278, L340.4): page key => path. */
final class PortalNav
{
    public const ITEMS = [
        'health' => '/',
        'logs' => '/logs',
        'requests' => '/requests',
        'app_health' => '/app-health',
        'app_versions' => '/app-versions',
        'audit' => '/audit',
        'security' => '/security',
        'incidents' => '/incidents',
        'platform' => '/platform',
        'backups' => '/backups',
        'users' => '/users',
        'jobs' => '/jobs',
        'maintenance' => '/maintenance',
        'accounts' => '/accounts',
        'settings' => '/settings',
        'retention' => '/retention',
        'alerts' => '/alerts',
    ];
}
