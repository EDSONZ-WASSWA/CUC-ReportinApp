<?php

namespace App\Support\Security;

use RuntimeException;

/**
 * The encrypted backup file (L242.1). A new random key per backup encrypts the gzip of the dump
 * with libsodium's secretstream (XChaCha20-Poly1305, authenticated in chunks); that key is sealed
 * (`crypto_box_seal`) to the system owners' X25519 public key, so the server and the IT admin hold
 * only ciphertext and only the owners' secret key opens it.
 *
 * Layout: MAGIC (7 bytes), the sealed key's length (2 bytes, big-endian) and the sealed key, the
 * secretstream header (24 bytes), then records of a 4-byte big-endian length and a ciphertext
 * chunk. The last record carries the FINAL tag; a file cut short, or changed anywhere, fails.
 */
final class BackupCipher
{
    public const MAGIC = "CUCBKP\x01";

    /** Plaintext bytes per encrypted chunk. */
    public const CHUNK = 262144;

    /** Test seam: when set, stands in for the check that ext-sodium can do the work. */
    public static ?bool $availableOverride = null;

    public static function available(): bool
    {
        return self::$availableOverride ?? (function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')
            && function_exists('sodium_crypto_box_seal'));
    }

    /** A base64 X25519 public key as bytes, or null when it is not one. */
    public static function publicKey(?string $base64): ?string
    {
        $raw = is_string($base64) ? base64_decode(trim($base64), true) : false;

        return is_string($raw) && strlen($raw) === SODIUM_CRYPTO_BOX_PUBLICKEYBYTES ? $raw : null;
    }

    /**
     * A key pair (secret then public, as `crypto_box_keypair` gives it) from the text of a secret
     * key file: the base64 of the 32-byte secret key, or of the 64-byte pair.
     */
    public static function keypairFromSecret(#[\SensitiveParameter] string $text): string
    {
        $raw = base64_decode(trim($text), true);
        if (is_string($raw) && strlen($raw) === SODIUM_CRYPTO_BOX_KEYPAIRBYTES) {
            return $raw;
        }
        if (! is_string($raw) || strlen($raw) !== SODIUM_CRYPTO_BOX_SECRETKEYBYTES) {
            throw new RuntimeException('The secret key file does not hold a backup secret key.');
        }

        return sodium_crypto_box_keypair_from_secretkey_and_publickey($raw, sodium_crypto_box_publickey_from_secretkey($raw));
    }

    /**
     * Decrypts a backup file to its gzip, written to $out. Returns the sha256 of what was written.
     *
     * @throws RuntimeException when the file is not a backup, is cut short or was changed, or the key does not open it
     */
    public static function decrypt(string $in, string $out, #[\SensitiveParameter] string $keypair): string
    {
        $src = @fopen($in, 'rb') ?: throw new RuntimeException('The backup file cannot be read.');
        $dst = @fopen($out, 'xb') ?: throw new RuntimeException('The output file exists already or cannot be written.');
        $hash = hash_init('sha256');
        $done = false;
        try {
            if (self::read($src, strlen(self::MAGIC)) !== self::MAGIC) {
                throw new RuntimeException('This is not an encrypted backup of this system.');
            }
            $sealedLength = unpack('n', self::read($src, 2))[1];
            $key = sodium_crypto_box_seal_open(self::read($src, $sealedLength), $keypair);
            if ($key === false) {
                throw new RuntimeException('This secret key does not open the backup.');
            }
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(
                self::read($src, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES), $key,
            );
            sodium_memzero($key);
            $final = false;
            while (! $final) {
                $length = self::read($src, 4, true);
                if ($length === '') {
                    throw new RuntimeException('The backup file is cut short.');
                }
                $pulled = sodium_crypto_secretstream_xchacha20poly1305_pull($state, self::read($src, unpack('N', $length)[1]));
                if ($pulled === false) {
                    throw new RuntimeException('The backup file was changed or is damaged.');
                }
                [$plain, $tag] = $pulled;
                fwrite($dst, $plain);
                hash_update($hash, $plain);
                $final = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
            }
            if (fread($src, 1) !== '') {
                throw new RuntimeException('The backup file has data after its end.');
            }
            $done = true;
        } finally {
            fclose($src);
            fclose($dst);
            if (! $done) {
                @unlink($out);
            }
        }

        return hash_final($hash);
    }

    /** Exactly $length bytes, or '' at the end when $endAllowed. */
    private static function read($handle, int $length, bool $endAllowed = false): string
    {
        if ($length === 0) {
            return '';
        }
        $data = '';
        while (strlen($data) < $length && ! feof($handle)) {
            $chunk = fread($handle, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        if ($data === '' && $endAllowed) {
            return '';
        }
        if (strlen($data) !== $length) {
            throw new RuntimeException('The backup file is cut short.');
        }

        return $data;
    }
}
