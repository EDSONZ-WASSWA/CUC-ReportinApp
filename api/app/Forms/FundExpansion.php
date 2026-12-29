<?php

namespace App\Forms;

use App\Support\CurrencyPlaces;
use App\Support\Settings\Settings;

/**
 * Phase 11 (L302.5, L304; docs/form-definition-v2.md 6.4, API_CONTRACT.md "Form definitions"): the
 * fund list becomes real columns and rows when a version is published and in the draft preview, so a
 * published version never changes when the setting does (D45). Pure apart from reading the settings;
 * idempotent: elements an earlier expansion generated (`generated: true`) are removed and made again.
 *
 * - `columns_from {setting: "money.fund_columns", after?}` on a repeating table: one `currency`
 *   column `fund_<key>` per active fund in the setting's order, then `local_1` … `local_N`
 *   (`treasury.local_columns_max`), after the column named by `after` (else at the end).
 * - `rows_from {setting: "money.fund_columns", kind: [...], of, prefix?, after?}` on a table: one
 *   calculated row per fund of the kinds listed, `sumcol($<of>.fund_<key>)`; `combined` adds one row
 *   per group, its remitted share.
 * - `sum_of_funds` (`all`, `trust`, `local`, or `{measure, of}`) and `combined_local: true` on a column
 *   or a table row get a generated `calc`.
 * - `seed_rows_from {setting: "money.denominations", column}` on a repeating table: `seed_rows`, one
 *   per note and coin of the conference currency, largest first.
 *
 * The share of a combined group that is remitted is (100 − money.combined_local_pct) / 100; the local
 * share is the group's sum minus the remitted share rounded at the fourth place, so the two always
 * add up to the whole (L304.3). Labels may hold `{local_pct}` and `{remitted_pct}`.
 */
final class FundExpansion
{
    /** The places the remitted share rounds to while a definition expands (L319.4). */
    private static int $places = 4;

    public const FUND_SETTING = 'money.fund_columns';

    public const DENOMINATION_SETTING = 'money.denominations';

    public const KINDS = ['trust', 'local', 'combined'];

    public const MEASURES = ['all', 'trust', 'local'];

    /** True when the definition has anything to expand. */
    public static function needed(array $definition): bool
    {
        foreach ($definition['sections'] ?? [] as $section) {
            if (is_array($section) && (isset($section['columns_from']) || isset($section['rows_from']) || isset($section['seed_rows_from']))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $definition  a v2 definition
     * @return array<string, mixed> the definition with real columns and rows
     */
    public static function expand(array $definition, ?int $conferenceId = null): array
    {
        if (! self::needed($definition)) {
            return $definition;
        }
        $settings = Settings::instance();
        $funds = self::activeFunds((array) $settings->get(self::FUND_SETTING, $conferenceId));
        $pct = max(0, min(100, (int) $settings->get('money.combined_local_pct', $conferenceId)));
        $locals = max(0, min(8, (int) $settings->get('treasury.local_columns_max', $conferenceId)));
        $currency = (string) ($settings->get('money.default_currency', $conferenceId) ?? '');
        $denominations = (array) $settings->get(self::DENOMINATION_SETTING, $conferenceId);

        return self::expandWith($definition, $funds, $pct, $locals, array_values((array) ($denominations[$currency] ?? [])),
            CurrencyPlaces::of($conferenceId, $currency));
    }

    /**
     * The expansion with its inputs given (tests and the shared vectors).
     *
     * @param  list<array<string, mixed>>  $funds  the active funds, in order
     * @param  list<int|float>  $denominations
     * @param  int  $places  the places the remitted share rounds to: the currency's (L319.4); 4 as before L319
     */
    public static function expandWith(array $definition, array $funds, int $pct, int $locals, array $denominations = [], int $places = 4): array
    {
        $previous = self::$places;
        self::$places = max(0, min(4, $places));
        try {
            return self::expandAll($definition, $funds, $pct, $locals, $denominations);
        } finally {
            self::$places = $previous;
        }
    }

    private static function expandAll(array $definition, array $funds, int $pct, int $locals, array $denominations): array
    {
        $tables = [];
        foreach ($definition['sections'] as $i => $section) {
            if (! is_array($section)) {
                continue;
            }
            if (($section['layout'] ?? null) === 'repeating_table' && is_array($section['columns_from'] ?? null)) {
                $section = self::expandColumns($section, $funds, $locals, $pct);
            }
            if (($section['layout'] ?? null) === 'repeating_table' && is_array($section['seed_rows_from'] ?? null)) {
                $column = (string) ($section['seed_rows_from']['column'] ?? '');
                $section['seed_rows'] = array_map(fn ($value) => [$column => $value], $denominations);
            }
            $definition['sections'][$i] = self::fillLabels($section, $pct);
            if (isset($section['key'])) {
                $tables[(string) $section['key']] = $definition['sections'][$i];
            }
        }
        foreach ($definition['sections'] as $i => $section) {
            if (! is_array($section) || ($section['layout'] ?? null) !== 'table') {
                continue;
            }
            if (is_array($section['rows_from'] ?? null)) {
                $section = self::expandRows($section, $funds, $pct, $locals);
            }
            $section['rows'] = array_map(fn ($row) => is_array($row) ? self::tableRowCalc($row, $section, $funds, $pct, $locals) : $row, $section['rows'] ?? []);
            $definition['sections'][$i] = self::fillLabels($section, $pct);
        }

        return $definition;
    }

    /** @return list<array<string, mixed>> active funds with a key, kind and label, by `order` */
    public static function activeFunds(array $setting): array
    {
        $funds = array_values(array_filter($setting, fn ($f) => is_array($f) && ($f['active'] ?? true) && is_string($f['key'] ?? null)
            && in_array($f['kind'] ?? null, self::KINDS, true)));
        usort($funds, fn ($a, $b) => [(int) ($a['order'] ?? 0), $a['key']] <=> [(int) ($b['order'] ?? 0), $b['key']]);

        return $funds;
    }

    /** The fund meta of an expanded column or row (`fund: {key, kind, group}`), or null. */
    public static function fundOf(array $element): ?array
    {
        return is_array($element['fund'] ?? null) && is_string($element['fund']['key'] ?? null) ? $element['fund'] : null;
    }

    /** The remitted share as a formula literal: 50 → "0.5". */
    public static function share(int $pct): string
    {
        return self::literal((100 - $pct) / 100);
    }

    private static function expandColumns(array $section, array $funds, int $locals, int $pct): array
    {
        $own = array_values(array_filter($section['columns'] ?? [], fn ($c) => ! (is_array($c) && ! empty($c['generated']))));
        $generated = [];
        foreach ($funds as $fund) {
            $generated[] = [
                'key' => 'fund_'.$fund['key'], 'label' => $fund['label'] ?? ['en' => $fund['key']], 'type' => 'currency', 'total' => 'sum',
                'fund' => array_filter(['key' => $fund['key'], 'kind' => $fund['kind'], 'group' => $fund['group'] ?? null], fn ($v) => $v !== null),
                'generated' => true,
            ];
        }
        for ($slot = 1; $slot <= $locals; $slot++) {
            $generated[] = [
                'key' => "local_{$slot}", 'label' => ['en' => "Local fund {$slot}"], 'type' => 'currency', 'total' => 'sum',
                'fund' => ['key' => "local_{$slot}", 'kind' => 'local'], 'local_slot' => $slot, 'generated' => true,
            ];
        }
        $after = $section['columns_from']['after'] ?? null;
        $at = count($own);
        foreach ($own as $j => $column) {
            if (is_array($column) && ($column['key'] ?? null) === $after) {
                $at = $j + 1;
            }
        }
        $columns = [...array_slice($own, 0, $at), ...$generated, ...array_slice($own, $at)];
        $fundColumns = array_values(array_filter($columns, fn ($c) => is_array($c) && self::fundOf($c) !== null));
        foreach ($columns as $j => $column) {
            if (! is_array($column) || ! empty($column['generated'])) {
                continue;
            }
            if (isset($column['sum_of_funds'])) {
                $measure = is_array($column['sum_of_funds']) ? (string) ($column['sum_of_funds']['measure'] ?? 'all') : (string) $column['sum_of_funds'];
                $columns[$j]['calc'] = self::sumExpr($fundColumns, $measure, $pct, fn (string $key) => '$'.$key);
                $columns[$j]['type'] = 'calculated';
            } elseif (! empty($column['combined_local'])) {
                $columns[$j]['calc'] = self::localShareExpr($fundColumns, $pct, fn (string $key) => '$'.$key);
                $columns[$j]['type'] = 'calculated';
            }
        }
        $section['columns'] = $columns;
        $section['columns_from']['expanded'] = ['funds' => count($funds), 'local_columns' => $locals, 'combined_local_pct' => $pct, 'share_places' => self::$places];

        return $section;
    }

    private static function expandRows(array $section, array $funds, int $pct, int $locals): array
    {
        $from = $section['rows_from'];
        $of = (string) ($from['of'] ?? '');
        $kinds = array_values(array_intersect(self::KINDS, (array) ($from['kind'] ?? self::KINDS)));
        $prefix = is_string($from['prefix'] ?? null) ? $from['prefix'] : 'fund_';
        $own = array_values(array_filter($section['rows'] ?? [], fn ($r) => ! (is_array($r) && ! empty($r['generated']))));
        $generated = [];
        $groups = [];
        foreach ($funds as $fund) {
            if ($fund['kind'] === 'combined') {
                $groups[(string) ($fund['group'] ?? 'combined')][] = $fund['key'];

                continue;
            }
            if (in_array($fund['kind'], $kinds, true)) {
                $generated[] = [
                    'key' => $prefix.$fund['key'], 'label' => $fund['label'] ?? ['en' => $fund['key']], 'type' => 'calculated',
                    'calc' => "sumcol(\${$of}.fund_{$fund['key']})", 'fund' => ['key' => $fund['key'], 'kind' => $fund['kind']], 'generated' => true,
                ];
            }
        }
        // A combined group's row sits where its first fund is, as the paper lists it.
        if (in_array('combined', $kinds, true)) {
            $label = $from['combined_label'] ?? ['en' => 'Combined Offerings - {remitted_pct}%'];
            $position = [];
            foreach ($groups as $group => $keys) {
                $sum = 'sum('.implode(', ', array_map(fn ($k) => "sumcol(\${$of}.fund_{$k})", $keys)).')';
                $row = [
                    'key' => $prefix.$group, 'label' => $label, 'type' => 'calculated',
                    'calc' => "round({$sum} * ".self::share($pct).', '.self::$places.')',
                    'fund' => ['key' => $group, 'kind' => 'combined', 'group' => $group], 'generated' => true,
                ];
                // After the fund that precedes the group's first fund in the setting.
                $index = 0;
                foreach ($funds as $fund) {
                    if ($fund['key'] === $keys[0]) {
                        break;
                    }
                    if (in_array($fund['kind'], $kinds, true) && $fund['kind'] !== 'combined') {
                        $index++;
                    }
                }
                $position[] = [$index, $row];
            }
            foreach (array_reverse($position) as [$index, $row]) {
                array_splice($generated, $index, 0, [$row]);
            }
        }
        if (in_array('local', $kinds, true)) {
            for ($slot = 1; $slot <= $locals; $slot++) {
                $generated[] = [
                    'key' => "{$prefix}local_{$slot}", 'label' => ['en' => "Local fund {$slot}"], 'type' => 'calculated',
                    'calc' => "sumcol(\${$of}.local_{$slot})", 'fund' => ['key' => "local_{$slot}", 'kind' => 'local'], 'local_slot' => $slot, 'generated' => true,
                ];
            }
        }
        $after = $from['after'] ?? null;
        $at = 0;
        foreach ($own as $j => $row) {
            if (is_array($row) && ($row['key'] ?? null) === $after) {
                $at = $j + 1;
            }
        }
        $section['rows'] = [...array_slice($own, 0, $at), ...$generated, ...array_slice($own, $at)];
        $section['rows_from']['expanded'] = ['rows' => count($generated), 'combined_local_pct' => $pct, 'share_places' => self::$places];

        return $section;
    }

    /** A table row's `sum_of_funds` / `combined_local` over the totals of the repeating table `of`. */
    private static function tableRowCalc(array $row, array $section, array $funds, int $pct, int $locals): array
    {
        if (! empty($row['generated']) || (! isset($row['sum_of_funds']) && empty($row['combined_local']))) {
            return $row;
        }
        $spec = $row['sum_of_funds'] ?? null;
        $of = (string) (is_array($spec) ? ($spec['of'] ?? '') : ($section['rows_from']['of'] ?? $section['funds_of'] ?? ''));
        $columns = [];
        foreach ($funds as $fund) {
            $columns[] = ['key' => 'fund_'.$fund['key'], 'fund' => ['key' => $fund['key'], 'kind' => $fund['kind'], 'group' => $fund['group'] ?? null]];
        }
        for ($slot = 1; $slot <= $locals; $slot++) {
            $columns[] = ['key' => "local_{$slot}", 'fund' => ['key' => "local_{$slot}", 'kind' => 'local']];
        }
        $ref = fn (string $key) => "sumcol(\${$of}.{$key})";
        if (isset($row['sum_of_funds'])) {
            $measure = is_array($spec) ? (string) ($spec['measure'] ?? 'all') : (string) $spec;
            $row['calc'] = self::sumExpr($columns, $measure, $pct, $ref);
        } else {
            $row['calc'] = self::localShareExpr($columns, $pct, $ref);
        }
        $row['type'] = 'calculated';

        return $row;
    }

    /**
     * `all`: every fund cell; `trust`: the trust funds plus the remitted share of each combined
     * group; `local`: the local funds and columns plus each group's local share.
     *
     * @param  list<array<string, mixed>>  $columns  columns with `fund` meta
     * @param  callable(string): string  $ref
     */
    private static function sumExpr(array $columns, string $measure, int $pct, callable $ref): string
    {
        $parts = [];
        $groups = [];
        foreach ($columns as $column) {
            $fund = self::fundOf($column);
            $kind = (string) ($fund['kind'] ?? '');
            if ($kind === 'combined') {
                $groups[(string) ($fund['group'] ?? 'combined')][] = $ref($column['key']);
                if ($measure === 'all') {
                    $parts[] = $ref($column['key']);
                }

                continue;
            }
            if ($measure === 'all' || $measure === $kind) {
                $parts[] = $ref($column['key']);
            }
        }
        if ($measure === 'trust') {
            foreach ($groups as $cells) {
                $parts[] = 'round(sum('.implode(', ', $cells).') * '.self::share($pct).', '.self::$places.')';
            }
        }
        if ($measure === 'local') {
            foreach ($groups as $cells) {
                $parts[] = self::groupLocal($cells, $pct);
            }
        }

        return $parts === [] ? 'null' : 'sum('.implode(', ', $parts).')';
    }

    private static function localShareExpr(array $columns, int $pct, callable $ref): string
    {
        $groups = [];
        foreach ($columns as $column) {
            $fund = self::fundOf($column);
            if (($fund['kind'] ?? null) === 'combined') {
                $groups[(string) ($fund['group'] ?? 'combined')][] = $ref($column['key']);
            }
        }
        $parts = array_map(fn ($cells) => self::groupLocal($cells, $pct), array_values($groups));

        return $parts === [] ? 'null' : 'sum('.implode(', ', $parts).')';
    }

    /** sum(group) − round(sum(group) × share, places): the rest, so the two shares make the whole (L319.4). */
    private static function groupLocal(array $cells, int $pct): string
    {
        $sum = 'sum('.implode(', ', $cells).')';

        return "({$sum} - round({$sum} * ".self::share($pct).', '.self::$places.'))';
    }

    /**
     * `{local_pct}` and `{remitted_pct}` in the labels of a section's elements and in its title
     * (L315.5.12, B19): the text as written is kept in `label_template` (`title_template` for a
     * title) with the percentage it was filled with, so publishing again after the setting changed
     * fills it from the template; a label changed since then becomes the new template.
     */
    private static function fillLabels(array $section, int $pct): array
    {
        foreach (['columns', 'rows', 'fields'] as $container) {
            foreach ((array) ($section[$container] ?? []) as $j => $element) {
                if (is_array($element) && isset($element['label'])) {
                    $section[$container][$j] = self::fillLabel($element, 'label', 'label_template', $pct);
                }
            }
        }
        if (isset($section['title'])) {
            $section = self::fillLabel($section, 'title', 'title_template', $pct);
        }

        return $section;
    }

    private static function fillLabel(array $element, string $key, string $templateKey, int $pct): array
    {
        $source = $element[$key];
        $template = is_array($element[$templateKey] ?? null) ? $element[$templateKey] : null;
        if ($template !== null && array_key_exists('label', $template)
            && self::swapPct($template['label'], (int) ($template['pct'] ?? $pct)) === $element[$key]) {
            $source = $template['label'];
        }
        if (! self::hasPct($source)) {
            unset($element[$templateKey]);

            return $element;
        }
        $element[$key] = self::swapPct($source, $pct);
        $element[$templateKey] = ['label' => $source, 'pct' => $pct];

        return $element;
    }

    private static function swapPct(mixed $label, int $pct): mixed
    {
        $swap = fn ($text) => is_string($text) ? strtr($text, ['{local_pct}' => (string) $pct, '{remitted_pct}' => (string) (100 - $pct)]) : $text;

        return is_array($label) ? array_map($swap, $label) : $swap($label);
    }

    private static function hasPct(mixed $label): bool
    {
        foreach (is_array($label) ? $label : [$label] as $text) {
            if (is_string($text) && (str_contains($text, '{local_pct}') || str_contains($text, '{remitted_pct}'))) {
                return true;
            }
        }

        return false;
    }

    private static function literal(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');

        return $text === '' || $text === '-0' ? '0' : $text;
    }
}
