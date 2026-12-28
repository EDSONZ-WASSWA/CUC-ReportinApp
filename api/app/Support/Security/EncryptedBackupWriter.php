<?php

namespace App\Support\Security;

use App\Exceptions\BackupFailed;

/**
 * Writes a backup as BackupCipher lays it out, gzip and encryption on the fly: the dump goes in as
 * SQL text and only ciphertext reaches the disk (L242.1, "no plaintext copy is ever written").
 * Keeps the sha256 of the file as written and of the gzip inside (what `backup:decrypt` gives back).
 */
final class EncryptedBackupWriter
{
    /** @var resource */
    private $handle;

    private \DeflateContext $deflate;

    private string $state;

    private string $buffer = '';

    private \HashContext $fileHash;

    private \HashContext $plainHash;

    private int $size = 0;

    private bool $open = true;

    public function __construct(private readonly string $path, string $publicKey)
    {
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            throw new BackupFailed('dump_failed', 'The backup file cannot be created.');
        }
        $this->handle = $handle;
        $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        $sealed = sodium_crypto_box_seal($key, $publicKey);
        [$this->state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        sodium_memzero($key);
        $this->deflate = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 9]);
        $this->fileHash = hash_init('sha256');
        $this->plainHash = hash_init('sha256');
        $this->put(BackupCipher::MAGIC.pack('n', strlen($sealed)).$sealed.$header);
    }

    /** SQL text of the dump, in order. */
    public function write(string $sql): void
    {
        if ($sql !== '') {
            $this->gzip((string) deflate_add($this->deflate, $sql, ZLIB_NO_FLUSH));
        }
    }

    /**
     * Ends the gzip and the stream (the FINAL record) and closes the file.
     *
     * @return array{sha256: string, plain_sha256: string, size: int}
     */
    public function finish(): array
    {
        $this->gzip((string) deflate_add($this->deflate, '', ZLIB_FINISH));
        $this->record($this->buffer, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        $this->buffer = '';
        if (! fflush($this->handle)) {
            throw new BackupFailed('dump_failed', 'The backup file cannot be written.');
        }
        fclose($this->handle);
        $this->open = false;
        sodium_memzero($this->state);

        return ['sha256' => hash_final($this->fileHash), 'plain_sha256' => hash_final($this->plainHash), 'size' => $this->size];
    }

    /** A run that failed: the partial file is removed. */
    public function abandon(): void
    {
        if ($this->open) {
            @fclose($this->handle);
            $this->open = false;
        }
        @unlink($this->path);
    }

    private function gzip(string $bytes): void
    {
        if ($bytes === '') {
            return;
        }
        hash_update($this->plainHash, $bytes);
        $this->buffer .= $bytes;
        while (strlen($this->buffer) >= BackupCipher::CHUNK) {
            $this->record(substr($this->buffer, 0, BackupCipher::CHUNK), SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
            $this->buffer = substr($this->buffer, BackupCipher::CHUNK);
        }
    }

    private function record(string $plain, int $tag): void
    {
        $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($this->state, $plain, '', $tag);
        $this->put(pack('N', strlen($cipher)).$cipher);
    }

    private function put(string $bytes): void
    {
        $written = @fwrite($this->handle, $bytes);
        if ($written !== strlen($bytes)) {
            $free = @disk_free_space(dirname($this->path));
            throw new BackupFailed($free !== false && $free < 16 * 1024 * 1024 ? 'disk_full' : 'dump_failed', 'The backup file cannot be written.');
        }
        hash_update($this->fileHash, $bytes);
        $this->size += strlen($bytes);
    }
}
