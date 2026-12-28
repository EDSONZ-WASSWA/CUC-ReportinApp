<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A backup run that could not finish (L242), with the code recorded on its row:
 * `backup_key_missing`, `encryption_unavailable`, `dump_failed` or `disk_full`.
 */
final class BackupFailed extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message = '', ?\Throwable $previous = null)
    {
        parent::__construct($message !== '' ? $message : $errorCode, 0, $previous);
    }
}
