<?php

namespace App\Services\Treasury;

use App\Models\Church;
use App\Models\Giver;
use App\Models\Period;
use App\Models\Submission;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * The cash-book rows of a church's treasury reports (L302.5): repeating tables of a giving section
 * with a `giver` column. Used by the rights export (L303.6), the register (#19, L308) and the
 * retention job. Amounts are read from the fund columns of the version the report was sent with,
 * as 4-place decimals (brick/math), never as floats.
 */
final class GiverRows
{
    /**
     * Every cash-book table of a definition: `[section key, giver column key, receipt column key|null, money columns]`
     * where each money column is `{key, fund|null, local_slot|null, label}`.
     *
     * @return list<array{section: string, giver: string, receipt: ?string, money: list<array{key: string, fund: ?string, local_slot: ?int, label: string}>}>
     */
    public static function tables(array $definition): array
    {
        $out = [];
        foreach ($definition['sections'] ?? [] as $section) {
            if (($section['layout'] ?? null) !== 'repeating_table' || ($section['personal_data'] ?? null) !== 'giving') {
                continue;
            }
            $giver = null;
            $receipt = null;
            $money = [];
            foreach ($section['columns'] ?? [] as $column) {
                $type = $column['type'] ?? null;
                if ($type === 'giver' && $giver === null) {
                    $giver = $column['key'];
                } elseif ($receipt === null && in_array($column['key'], ['receipt_no', 'receipt'], true)) {
                    $receipt = $column['key'];
                } elseif ($type === 'currency' && (isset($column['fund']) || isset($column['local_slot']))) {
                    $money[] = [
                        'key' => $column['key'],
                        'fund' => isset($column['fund']['key']) ? (string) $column['fund']['key'] : null,
                        'local_slot' => isset($column['local_slot']) ? (int) $column['local_slot'] : null,
                        'label' => self::label($column['label'] ?? $column['key']),
                    ];
                }
            }
            if ($giver !== null) {
                $out[] = ['section' => $section['key'], 'giver' => $giver, 'receipt' => $receipt, 'money' => $money];
            }
        }

        return $out;
    }

    /** The ids that count as this giver: the giver and every giver merged into them (L303.4). */
    public static function idsOf(Giver $giver): array
    {
        return array_values(array_unique(array_merge([(int) $giver->id], Giver::query()->withTrashed()
            ->where('merged_into_id', $giver->id)->pluck('id')->map(fn ($id) => (int) $id)->all())));
    }

    /**
     * The church's reports on treasury forms with a cash book, newest Sabbath first.
     *
     * @return Collection<int, Submission>
     */
    public static function submissions(Church $church, bool $sentOnly, ?string $from = null, ?string $to = null): Collection
    {
        $formIds = TreasuryAccess::treasuryFormIds();
        if ($formIds === []) {
            return collect();
        }

        return Submission::query()->with(['formVersion', 'period'])
            ->where('church_id', $church->id)->whereIn('form_id', $formIds)
            ->when($sentOnly, fn ($q) => $q->where('status', 'submitted'))
            ->when($from !== null || $to !== null, fn ($q) => $q->whereHas('period', function ($p) use ($from, $to) {
                if ($from !== null) {
                    $p->where('ends_on', '>=', $from);
                }
                if ($to !== null) {
                    $p->where('starts_on', '<=', $to);
                }
            }))
            ->get()
            ->filter(fn (Submission $s) => $s->formVersion !== null && self::tables((array) $s->formVersion->definition) !== [])
            ->sortByDesc(fn (Submission $s) => $s->period?->starts_on?->toDateString())
            ->values();
    }

    /**
     * The rows of one giver (and those merged into them) across the church's reports.
     *
     * @return list<array{submission_id: int, reference_no: ?string, status: string, sabbath: ?string, period: ?string, row: int, receipt_no: mixed, amounts: array<string, string>, labels: array<string, string>}>
     */
    public static function rowsOf(Giver $giver): array
    {
        $ids = self::idsOf($giver);
        $church = Church::query()->withTrashed()->findOrFail($giver->church_id);
        $out = [];
        foreach (self::submissions($church, false) as $submission) {
            $answers = (array) $submission->answers;
            foreach (self::tables((array) $submission->formVersion->definition) as $table) {
                foreach ((array) ($answers[$table['section']] ?? []) as $i => $row) {
                    if (! is_array($row) || ! is_int($i)) {
                        continue;
                    }
                    $cell = $row[$table['giver']] ?? null;
                    if (! is_array($cell) || ! in_array((int) ($cell['giver_id'] ?? 0), $ids, true)) {
                        continue;
                    }
                    $amounts = [];
                    $labels = [];
                    foreach ($table['money'] as $m) {
                        $amounts[$m['key']] = self::decimal($row[$m['key']] ?? null);
                        $labels[$m['key']] = $m['label'];
                    }
                    $out[] = [
                        'submission_id' => (int) $submission->id,
                        'reference_no' => $submission->reference_no,
                        'status' => (string) $submission->status,
                        'sabbath' => self::sabbathOf($submission->period),
                        'period' => $submission->period?->label,
                        'row' => $i + 1,
                        'receipt_no' => $table['receipt'] !== null ? ($row[$table['receipt']] ?? null) : null,
                        'name' => (string) ($cell['name'] ?? ''),
                        'amounts' => $amounts,
                        'labels' => $labels,
                    ];
                }
            }
        }

        return $out;
    }

    /** The Sabbath (Saturday) of a weekly period, or its first day for any other period. */
    public static function sabbathOf(?Period $period): ?string
    {
        if ($period === null) {
            return null;
        }
        if ($period->cycle !== 'weekly') {
            return $period->starts_on?->toDateString();
        }
        $day = $period->ends_on->copy();
        while ($day->dayOfWeek !== 6 && $day->greaterThan($period->starts_on)) {
            $day = $day->subDay();
        }

        return $day->toDateString();
    }

    /** A stored money value as a 4-place decimal string; empty and non-numbers are zero. */
    public static function decimal(mixed $value): string
    {
        if ($value === null || $value === '' || is_bool($value) || is_array($value)) {
            return '0.0000';
        }
        if (is_float($value)) {
            $value = number_format($value, 10, '.', '');
        }
        $value = trim((string) $value);
        if (preg_match('/^-?\d+(\.\d+)?$/', $value) !== 1) {
            return '0.0000';
        }

        return (string) BigDecimal::of($value)->toScale(4, RoundingMode::HalfUp);
    }

    private static function label(mixed $label): string
    {
        return is_array($label) ? (string) ($label['en'] ?? reset($label) ?: '') : (string) $label;
    }
}
