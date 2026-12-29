<?php

namespace App\Console\Commands;

use App\Support\Security\BackupCipher;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * L242.1: the system owners open a backup offline with their secret key. Writes the `.sql.gz`
 * beside the file (or at --out) and, with --sha256, checks it against the backup's `plain_sha256`.
 */
class BackupDecrypt extends Command
{
    protected $signature = 'backup:decrypt {file : the .sql.gz.enc file}
        {--secret-key-file= : a file holding the secret key printed by backup:keypair}
        {--out= : where to write the .sql.gz (default: the file name without .enc)}
        {--sha256= : the backup\'s plain_sha256, to check the result}';

    protected $description = 'Decrypt a backup offline with the system owners\' secret key';

    public function handle(): int
    {
        if (! BackupCipher::available()) {
            $this->error('The PHP sodium extension is not available.');

            return self::FAILURE;
        }
        $file = (string) $this->argument('file');
        $keyFile = (string) $this->option('secret-key-file');
        if ($keyFile === '' || ! is_file($keyFile)) {
            $this->error('Give --secret-key-file, the file that holds the secret key.');

            return self::FAILURE;
        }
        $out = (string) ($this->option('out') ?: preg_replace('/\.enc$/', '', $file));
        if ($out === $file) {
            $out = $file.'.sql.gz';
        }
        try {
            $keypair = BackupCipher::keypairFromSecret((string) file_get_contents($keyFile));
            $sha256 = BackupCipher::decrypt($file, $out, $keypair);
            sodium_memzero($keypair);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $expected = strtolower(trim((string) $this->option('sha256')));
        if ($expected !== '' && ! hash_equals($expected, $sha256)) {
            @unlink($out);
            $this->error('The decrypted file does not match the sha256 given; it was removed.');

            return self::FAILURE;
        }
        $this->info("Written: {$out}");
        $this->line("sha256: {$sha256}".($expected !== '' ? ' (matches)' : ''));
        $this->line('Restore it as docs/backup-restore.md says.');

        return self::SUCCESS;
    }
}
