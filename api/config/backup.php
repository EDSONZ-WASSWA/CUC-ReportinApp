<?php

return [
    // Optional absolute path to mysqldump; when set (and the binary works) it is
    // preferred over the built-in PHP dumper. Bogus paths fall back automatically.
    'mysqldump' => env('BACKUP_MYSQLDUMP'),

    // L242.1: the system owners' X25519 public key, base64 (`php artisan backup:keypair` prints one).
    // Every backup's own key is sealed to it; only the matching secret key, kept offline by the
    // owners, opens a backup. Production refuses to run without it (backup_key_missing); local and
    // testing runs use a generated key kept in storage/app/backup-dev-keypair.txt.
    'public_key' => env('BACKUP_PUBLIC_KEY'),

    // L242.3: the system owners' email addresses, comma-separated, told when a backup fails.
    'owner_alert_emails' => env('OWNER_ALERT_EMAILS'),

    // Where the encrypted files are written (never a public disk).
    'directory' => storage_path('app/backups'),
];
