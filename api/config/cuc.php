<?php

/*
 * CUC reporting behaviour that is not yet an IT-admin setting screen (p2 moves these to settings
 * rows). Each value is one place to change a decided or recommended rule.
 */
return [
    // D75 (N18): a receiving unit's copy is marked received the first time a member of that unit opens it.
    'auto_receipt_on_open' => (bool) env('CUC_AUTO_RECEIPT_ON_OPEN', true),

    // N7 (recommended, unconfirmed): the approver picks 1–72 hours, default 24.
    'intervention_hours' => ['default' => 24, 'max' => 72],

    // D35: the IT admin grants an edit request for a set time.
    'edit_grant_hours' => ['default' => 24, 'max' => 168],

    // D31, D63, N2 (recommended, unconfirmed: a warning, not a block): the usual number of holders per post.
    // Phase 5 (design section 6): the version written into a form export file (`app_version`).
    'app_version' => env('CUC_APP_VERSION', '1.0.0'),

    // Phase 9 part 7 (L252.3): the release file the build writes beside the code, and the history
    // `release:record` appends it to on each deploy (both read by the system status page).
    'release' => [
        'file' => base_path('release.json'),
        'history' => storage_path('app/releases.json'),
    ],

    'usual_pattern' => [
        'zone' => ['zone_leader' => 1],
        'district' => ['district_pastor' => 1],
        'church' => ['church_treasurer' => 1, 'assistant_treasurer' => 1],
        'office' => ['holder' => 1],
    ],

    // Phase 10 (L266.1): the owner portal's host, e.g. owner.cucreports.org. Empty: no portal at all
    // (no portal route is registered). Tests use owner.localhost.
    'owner_portal' => [
        'host' => strtolower(trim((string) env('OWNER_PORTAL_HOST', ''))),
        // L267.3: 15 minutes idle (the session lifetime there) and 8 hours at most from sign-in.
        'idle_minutes' => 15,
        'max_hours' => 8,
        // The second step's challenge at sign-in: 10 minutes and 5 tries, as the app's.
        'challenge_minutes' => 10,
        'challenge_attempts' => 5,
    ],

    // Phase 10 (L268, L269): where the request lines and slow queries are written and whether they
    // are (tests turn them off unless a test needs them). The maintenance switch and the minimum
    // versions are cached in a store that needs no database read (L274.3); tests use the array store.
    'observability' => [
        'directory' => env('CUC_OBSERVABILITY_DIR', storage_path('logs')),
        'request_lines' => (bool) env('CUC_REQUEST_LINES', true),
        'slow_queries' => (bool) env('CUC_SLOW_QUERIES', true),
        'cache_store' => env('CUC_OBSERVABILITY_CACHE', 'file'),
        // requests:aggregate's own state: the byte offset it has read to in each day's file.
        'offsets' => storage_path('app/requests-aggregate.json'),
    ],
];
