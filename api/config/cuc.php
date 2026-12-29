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
];
