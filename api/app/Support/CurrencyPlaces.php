<?php

namespace App\Support;

use App\Models\Currency;
use App\Support\Settings\Settings;

/**
 * The decimal places of a currency in the conference's currencies list (L319.4, D92): UGX has
 * none. The default currency when no code is given; 2 when the list does not have it, as
 * `GET /config` answers.
 */
final class CurrencyPlaces
{
    public const UNKNOWN = 2;

    public static function of(?int $conferenceId = null, ?string $code = null): int
    {
        $settings = Settings::instance();
        $conferenceId = $settings->conferenceId($conferenceId);
        $code ??= (string) ($settings->get('money.default_currency', $conferenceId) ?? '');
        if ($conferenceId === null || $code === '') {
            return self::UNKNOWN;
        }
        $places = Currency::withoutGlobalScope('conference')->where('conference_id', $conferenceId)->where('code', $code)->value('decimals');

        return $places === null ? self::UNKNOWN : max(0, min(4, (int) $places));
    }
}
