<?php

namespace App\Support\Owner;

/**
 * Server-drawn SVG lines for the portal (L266.2): numbers only in the markup, coloured by the
 * stylesheet's classes, so the strict CSP needs no inline style.
 */
final class Svg
{
    /**
     * @param  list<int|float|null>  $values  one series, oldest first (null: no data, drawn as 0)
     * @param  list<int|float|null>|null  $second  an optional second series on the same scale
     */
    public static function line(array $values, ?array $second = null, string $label = '', int $width = 600, int $height = 80): string
    {
        $all = array_map('floatval', array_merge($values, $second ?? []));
        $max = max(1.0, ...($all === [] ? [1.0] : $all));
        $path = fn (array $series) => self::points($series, $max, $width, $height);
        $out = '<svg class="chart" viewBox="0 0 '.$width.' '.$height.'" preserveAspectRatio="none" role="img" aria-label="'
            .e($label).'"><line class="axis" x1="0" y1="'.($height - 1).'" x2="'.$width.'" y2="'.($height - 1).'"/>';
        if (count($values) > 0) {
            $out .= '<polyline class="line" points="'.$path($values).'"/>';
        }
        if ($second !== null && count($second) > 0) {
            $out .= '<polyline class="line second" points="'.$path($second).'"/>';
        }

        return $out.'</svg>';
    }

    /** @param  list<int|float|null>  $series */
    private static function points(array $series, float $max, int $width, int $height): string
    {
        $n = count($series);
        $step = $n > 1 ? $width / ($n - 1) : 0;
        $points = [];
        foreach (array_values($series) as $i => $value) {
            $x = $n > 1 ? $i * $step : $width / 2;
            $y = ($height - 2) - ((float) $value / $max) * ($height - 6);
            $points[] = round($x, 1).','.round($y, 1);
        }

        return implode(' ', $points);
    }
}
