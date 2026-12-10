<?php

return [
    // Optional absolute path to mysqldump; when set (and the binary works) it is
    // preferred over the built-in PHP dumper. Bogus paths fall back automatically.
    'mysqldump' => env('BACKUP_MYSQLDUMP'),
];
