<?php

namespace App\Support\Security;

use App\Support\Settings\Settings;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The owner portal's IP allow-list (L267.4): IPv4 or IPv6 addresses and CIDR ranges
 * (`41.210.0.0/16`, `2001:db8::/32`). Matching is Symfony's IpUtils.
 */
final class IpRanges
{
    public static function valid(string $item): bool
    {
        $item = trim($item);
        if ($item === '' || strlen($item) > 64) {
            return false;
        }
        [$address, $bits] = str_contains($item, '/') ? explode('/', $item, 2) : [$item, null];
        $v4 = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $v6 = ! $v4 && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        if (! $v4 && ! $v6) {
            return false;
        }
        if ($bits === null) {
            return true;
        }
        if (preg_match('/^\d{1,3}$/', $bits) !== 1) {
            return false;
        }

        return (int) $bits >= 0 && (int) $bits <= ($v4 ? 32 : 128);
    }

    /** One spelling per entry: IPv6 compressed and lower-case. */
    public static function normalise(string $item): string
    {
        $item = trim($item);
        [$address, $bits] = str_contains($item, '/') ? explode('/', $item, 2) : [$item, null];
        $packed = @inet_pton($address);
        $address = $packed === false ? $address : (string) inet_ntop($packed);

        return $bits === null ? $address : $address.'/'.(int) $bits;
    }

    /**
     * Does the list let $ip in? An empty list lets every address in.
     *
     * @param  list<string>  $ranges
     */
    public static function allows(array $ranges, ?string $ip): bool
    {
        if ($ranges === []) {
            return true;
        }

        return $ip !== null && $ip !== '' && IpUtils::checkIp($ip, $ranges);
    }

    /**
     * The owners' current list (`portal.ip_allowlist`).
     *
     * @return list<string>
     */
    public static function current(): array
    {
        $value = Settings::instance()->system('portal.ip_allowlist');

        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }
}
