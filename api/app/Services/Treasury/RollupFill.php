<?php

namespace App\Services\Treasury;

use App\Exceptions\AppException;
use App\Models\Period;
use App\Models\Submission;
use App\Services\Structure\StructureTimeline;
use App\Support\FiscalCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;

/**
 * Phase 11 (L307.4, schema 6.5): fields with `rollup` are filled from the final week totals for a
 * church that is live (`treasury_live_from` on or before the period's start), on every save and
 * send; before that date they are typed as before. The exact sums travel as 4-place strings in
 * `rollups`; the answer holds the number as every currency answer does.
 */
final class RollupFill
{
    /**
     * @return array{0: array, 1: array<string, array{value: string, currency: string, weeks_final: int, weeks_expected: int, locked: bool}>}
     */
    public static function apply(Submission $submission, array $definition, array $answers): array
    {
        if (! self::has($definition)) {
            return [$answers, []];
        }
        $submission->loadMissing('period');
        $period = $submission->period;
        if ($period === null) {
            return [$answers, []];
        }
        $meta = [];
        $start = $period->starts_on->toDateString();
        $currency = TreasuryRollups::currency((int) $submission->conference_id);
        foreach ($definition['sections'] ?? [] as $section) {
            $key = $section['key'];
            $layout = $section['layout'] ?? null;
            if ($layout === 'fields') {
                $churches = $submission->church_id !== null ? [(int) $submission->church_id]
                    : ($submission->district_id !== null ? StructureTimeline::churchIds((int) $submission->district_id, $start) : []);
                foreach ($section['fields'] ?? [] as $field) {
                    if (! is_array($field['rollup'] ?? null)) {
                        continue;
                    }
                    $live = TreasuryRollups::liveChurchIds($churches, $start);
                    if ($churches === [] || count($live) !== count($churches)) {
                        continue;
                    }
                    $figure = self::figure($submission, $period, $live, $field['rollup'], $field['rollup']['part'] ?? 'period');
                    $answers[$key][$field['key']] = self::answer($field, $figure['value']);
                    $meta["{$key}.{$field['key']}"] = $figure + ['currency' => $currency, 'locked' => true];
                }
            } elseif ($layout === 'church_table') {
                $columns = array_filter($section['columns'] ?? [], fn ($c) => is_array($c['rollup'] ?? null));
                if ($columns === []) {
                    continue;
                }
                foreach ((array) ($answers[$key] ?? []) as $rowKey => $row) {
                    $churchId = is_array($row) ? (int) ($row['_church_id'] ?? 0) : 0;
                    if ($churchId === 0 || TreasuryRollups::liveChurchIds([$churchId], $start) === []) {
                        continue;
                    }
                    foreach ($columns as $column) {
                        $figure = self::figure($submission, $period, [$churchId], $column['rollup'], $column['rollup']['part'] ?? 'period');
                        $answers[$key][$rowKey][$column['key']] = self::answer($column, $figure['value']);
                        $meta["{$key}.{$rowKey}.{$column['key']}"] = $figure + ['currency' => $currency, 'locked' => true];
                    }
                }
            } elseif ($layout === 'blocks') {
                foreach ((array) ($answers[$key] ?? []) as $blockKey => $block) {
                    $churchId = is_array($block) ? (int) ($block['_church_id'] ?? 0) : 0;
                    if ($churchId === 0 || TreasuryRollups::liveChurchIds([$churchId], $start) === []) {
                        continue;
                    }
                    foreach ($section['block_sections'] ?? [] as $sub) {
                        if (($sub['layout'] ?? null) !== 'matrix') {
                            continue;
                        }
                        $columnTypes = collect($sub['columns'] ?? [])->keyBy('key');
                        foreach ($sub['rows'] ?? [] as $row) {
                            if (! is_array($row['rollup']['parts'] ?? null)) {
                                continue;
                            }
                            foreach ($row['rollup']['parts'] as $columnKey => $part) {
                                $figure = self::figure($submission, $period, [$churchId], $row['rollup'], (string) $part);
                                $column = (array) ($columnTypes->get($columnKey) ?? []);
                                $answers[$key][$blockKey][$sub['key']][$row['key']][$columnKey] = self::answer(['type' => $row['type'] ?? $column['type'] ?? 'currency'], $figure['value']);
                                $meta["{$key}.{$blockKey}.{$sub['key']}.{$row['key']}.{$columnKey}"] = $figure + ['currency' => $currency, 'locked' => true];
                            }
                        }
                    }
                }
            }
        }

        return [$answers, $meta];
    }

    /** Whether a definition has any `rollup` (cheap: the JSON is searched once). */
    public static function has(array $definition): bool
    {
        return str_contains((string) json_encode($definition), '"rollup"');
    }

    /** The paths a definition fills for a report today, without the values (for the save guard). @return list<string> */
    public static function paths(Submission $submission, array $definition, array $answers): array
    {
        if (! self::has($definition)) {
            return [];
        }

        return array_keys(self::apply($submission, $definition, $answers)[1]);
    }

    /** Whether two answer paths are the same, or one holds the other. */
    public static function overlaps(string $a, string $b): bool
    {
        return $a === $b || str_starts_with($a, $b.'.') || str_starts_with($b, $a.'.');
    }

    /**
     * B7: what a draft's save typed into a locked field and the server replaced with the figure of
     * the weekly totals (`rollup_ignored`). A value equal to the kept one, or none, is not listed.
     *
     * @param  list<string>|null  $changedPaths
     * @return list<array{path: string, typed: mixed, value: string}>
     */
    public static function ignored(Submission $saved, array $sent, ?array $changedPaths): array
    {
        $definition = (array) ($saved->formVersion?->definition ?? []);
        if (! self::has($definition)) {
            return [];
        }
        $answers = (array) ($saved->answers ?? []);
        $out = [];
        foreach (self::apply($saved, $definition, $answers)[1] as $path => $meta) {
            if ($changedPaths !== null && ! collect($changedPaths)->contains(fn ($p) => self::overlaps((string) $p, $path))) {
                continue;
            }
            if (! Arr::has($sent, $path)) {
                continue;
            }
            $typed = Arr::get($sent, $path);
            if ($typed === null || $typed === '' || is_array($typed)
                || GiverRows::decimal($typed) === GiverRows::decimal(Arr::get($answers, $path))) {
                continue;
            }
            $out[] = ['path' => $path, 'typed' => $typed, 'value' => $meta['value']];
        }

        return $out;
    }

    /** B7: an edit after the send that names a locked path is refused (`422 rollup_locked`). */
    public static function assertNotLocked(Submission $submission, array $definition, array $changedPaths): void
    {
        $locked = self::paths($submission, $definition, (array) ($submission->answers ?? []));
        $hit = array_values(array_filter($locked, fn (string $l) => collect($changedPaths)->contains(fn ($p) => self::overlaps((string) $p, $l))));
        if ($hit !== []) {
            throw new AppException(422, 'rollup_locked', details: ['paths' => $hit]);
        }
    }

    /** @return array{value: string, weeks_final: int, weeks_expected: int} */
    private static function figure(Submission $submission, Period $period, array $churchIds, array $rollup, string $part): array
    {
        [$from, $to] = self::range($period, $part, (int) $submission->conference_id);
        $selector = array_intersect_key($rollup, ['fund' => 1, 'kind' => 1, 'group' => 1]);
        $sum = TreasuryRollups::sum($churchIds, $from, $to, $selector, (string) ($rollup['measure'] ?? 'total'));

        return ['value' => $sum['value'], 'weeks_final' => $sum['weeks'], 'weeks_expected' => self::sabbaths($from, $to) * count($churchIds)];
    }

    /** [from, to] of a period part (L307.2): a Sabbath counts in the month it falls in. */
    public static function range(Period $period, string $part, int $conferenceId): array
    {
        $start = CarbonImmutable::parse($period->starts_on->toDateString());
        $end = CarbonImmutable::parse($period->ends_on->toDateString());

        return match ($part) {
            'month_1', 'month_2', 'month_3' => (function () use ($start, $end, $part) {
                $month = $start->addMonthsNoOverflow((int) substr($part, -1) - 1)->startOfMonth();
                $last = $month->endOfMonth();

                return [$month->toDateString(), ($last->greaterThan($end) ? $end : $last)->toDateString()];
            })(),
            'ytd' => [FiscalCalendar::yearStart($end->toDateString(), $conferenceId)->toDateString(), $end->toDateString()],
            default => [$start->toDateString(), $end->toDateString()],
        };
    }

    /** The number of Saturdays in [from, to]. */
    public static function sabbaths(string $from, string $to): int
    {
        $day = CarbonImmutable::parse($from);
        $last = CarbonImmutable::parse($to);
        if ($day->greaterThan($last)) {
            return 0;
        }
        $first = $day->dayOfWeek === 6 ? $day : $day->next(CarbonImmutable::SATURDAY);

        return $first->greaterThan($last) ? 0 : intdiv((int) $first->diffInDays($last), 7) + 1;
    }

    private static function answer(array $element, string $value): int|float
    {
        return ($element['type'] ?? 'currency') === 'integer' ? (int) round((float) $value) : (float) $value;
    }
}
