<?php

namespace App\Console\Commands;

use App\Support\Security\BackupCipher;
use Illuminate\Console\Command;

/**
 * L242.1: prints a new key pair for the system owners. The public key goes into `.env`
 * (BACKUP_PUBLIC_KEY); the secret key is kept offline by the owners and opens every backup made
 * with that public key. Nothing is written to disk or to the log.
 */
class BackupKeypair extends Command
{
    protected $signature = 'backup:keypair';

    protected $description = 'Print a new backup key pair (public key for .env, secret key for the system owners to keep offline)';

    public function handle(): int
    {
        if (! BackupCipher::available()) {
            $this->error('The PHP sodium extension is not available.');

            return self::FAILURE;
        }
        $pair = sodium_crypto_box_keypair();
        $this->line('Public key, for .env on the server:');
        $this->line('BACKUP_PUBLIC_KEY='.base64_encode(sodium_crypto_box_publickey($pair)));
        $this->newLine();
        $this->line('Secret key, for the system owners only. Save this line in a file kept offline (never on the server).');
        $this->line('Without it no backup made with this public key can be opened:');
        $this->line(base64_encode(sodium_crypto_box_secretkey($pair)));
        sodium_memzero($pair);

        return self::SUCCESS;
    }
}
