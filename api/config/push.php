<?php

return [
    /*
    | Expo push for native apps; Web Push (VAPID) for browsers. Both are optional —
    | when unconfigured the in-app inbox keeps working and push is skipped.
    */
    'expo' => [
        'endpoint' => env('EXPO_PUSH_ENDPOINT', 'https://exp.host/--/api/v2/push/send'),
        'access_token' => env('EXPO_ACCESS_TOKEN'),
    ],

    'vapid' => [
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'subject' => env('VAPID_SUBJECT', 'mailto:admin@example.test'),
    ],
];
