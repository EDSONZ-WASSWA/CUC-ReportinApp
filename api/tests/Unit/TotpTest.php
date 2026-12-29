<?php

use App\Support\Security\Base32;
use App\Support\Security\Totp;

/*
 * L238.1: TOTP and Base32 are written by hand, so they are checked against the RFCs' own vectors:
 * RFC 4648 section 10 (Base32), RFC 4226 appendix D (HOTP) and RFC 6238 appendix B (TOTP).
 */

dataset('rfc4648 base32', [
    ['', ''],
    ['f', 'MY======'],
    ['fo', 'MZXQ===='],
    ['foo', 'MZXW6==='],
    ['foob', 'MZXW6YQ='],
    ['fooba', 'MZXW6YTB'],
    ['foobar', 'MZXW6YTBOI======'],
]);

test('Base32 encodes and decodes the RFC 4648 section 10 vectors', function (string $plain, string $encoded) {
    expect(Base32::encode($plain))->toBe($encoded)
        ->and(Base32::decode($encoded))->toBe($plain)
        ->and(Base32::encode($plain, pad: false))->toBe(rtrim($encoded, '='))
        ->and(Base32::decode(rtrim($encoded, '=')))->toBe($plain)
        ->and(Base32::decode(strtolower($encoded)))->toBe($plain);
})->with('rfc4648 base32');

test('Base32 refuses what no encoder writes', function (string $bad) {
    expect(fn () => Base32::decode($bad))->toThrow(InvalidArgumentException::class);
})->with(['M', 'MZX', 'MZXW6Y', 'MZ1W', 'MZ W6===', 'MZ======' /* bits left over that are not zero */]);

test('Base32 round-trips random secrets of the length the second step uses', function () {
    foreach (range(1, 50) as $_) {
        $bytes = Totp::newSecret();
        $text = Base32::encode($bytes, pad: false);
        expect(strlen($bytes))->toBe(20)
            ->and($text)->toMatch('/^[A-Z2-7]{32}$/')
            ->and(Base32::decode($text))->toBe($bytes);
    }
});

test('HOTP matches RFC 4226 appendix D', function () {
    $expected = ['755224', '287082', '359152', '969429', '338314', '254676', '287922', '162583', '399871', '520489'];
    foreach ($expected as $counter => $code) {
        expect(Totp::hotp('12345678901234567890', $counter))->toBe($code);
    }
});

dataset('rfc6238 appendix b', [
    [59, '94287082', 'sha1'], [59, '46119246', 'sha256'], [59, '90693936', 'sha512'],
    [1111111109, '07081804', 'sha1'], [1111111109, '68084774', 'sha256'], [1111111109, '25091201', 'sha512'],
    [1111111111, '14050471', 'sha1'], [1111111111, '67062674', 'sha256'], [1111111111, '99943326', 'sha512'],
    [1234567890, '89005924', 'sha1'], [1234567890, '91819424', 'sha256'], [1234567890, '93441116', 'sha512'],
    [2000000000, '69279037', 'sha1'], [2000000000, '90698825', 'sha256'], [2000000000, '38618901', 'sha512'],
    [20000000000, '65353130', 'sha1'], [20000000000, '77737706', 'sha256'], [20000000000, '47863826', 'sha512'],
]);

test('TOTP matches RFC 6238 appendix B', function (int $time, string $code, string $algorithm) {
    $seeds = [
        'sha1' => '12345678901234567890',
        'sha256' => '12345678901234567890123456789012',
        'sha512' => '1234567890123456789012345678901234567890123456789012345678901234',
    ];
    expect(Totp::at($seeds[$algorithm], $time, 8, $algorithm))->toBe($code);
})->with('rfc6238 appendix b');

test('verify accepts one step either side, never a used step, and only six digits', function () {
    $key = '12345678901234567890';
    $now = 1_111_111_111; // step 37037037
    $step = Totp::step($now);
    $code = fn (int $s) => Totp::hotp($key, $s);

    expect(Totp::verify($key, $code($step), $now))->toBe($step)
        ->and(Totp::verify($key, $code($step - 1), $now))->toBe($step - 1)
        ->and(Totp::verify($key, $code($step + 1), $now))->toBe($step + 1)
        ->and(Totp::verify($key, $code($step - 2), $now))->toBeNull()
        ->and(Totp::verify($key, $code($step + 2), $now))->toBeNull()
        // A step already used is refused, and so is any earlier one.
        ->and(Totp::verify($key, $code($step), $now, lastStep: $step))->toBeNull()
        ->and(Totp::verify($key, $code($step - 1), $now, lastStep: $step - 1))->toBeNull()
        ->and(Totp::verify($key, $code($step + 1), $now, lastStep: $step))->toBe($step + 1)
        ->and(Totp::verify($key, substr($code($step), 0, 5), $now))->toBeNull()
        ->and(Totp::verify($key, $code($step).'0', $now))->toBeNull()
        ->and(Totp::verify($key, 'abcdef', $now))->toBeNull();
});

test('the otpauth URI carries the issuer, the account and the six-digit, 30-second SHA-1 settings', function () {
    $uri = Totp::uri('CUC Reporting', 'pastor@example.test', 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP');

    expect($uri)->toBe('otpauth://totp/CUC%20Reporting:pastor%40example.test?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'
        .'&issuer=CUC%20Reporting&algorithm=SHA1&digits=6&period=30');
});
