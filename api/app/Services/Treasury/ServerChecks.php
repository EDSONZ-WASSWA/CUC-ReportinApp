<?php

namespace App\Services\Treasury;

use App\Forms\Definition;
use App\Models\Submission;
use App\Models\TreasuryWeekTotal;
use App\Support\Settings\Settings;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Phase 11 (L306, schema 7.3): checks the formula language cannot express, run by the server at
 * the dry run and the send. Today only `usual_range`: a fund's amount this week against the
 * church's last final weeks (median and MAD). Always a warning, acknowledged with a note.
 */
final class ServerChecks
{
    /** @return list<array<string, mixed>> violations shaped like formula warnings */
    public static function evaluate(Definition $definition, Submission $submission, array $answers): array
    {
        $out = [];
        foreach ($definition->serverChecks() as $check) {
            if (($check['server'] ?? null) === 'usual_range') {
                array_push($out, ...self::usualRange($check, $definition->data, $submission, $answers));
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function usualRange(array $check, array $definition, Submission $submission, array $answers): array
    {
        if ($submission->church_id === null) {
            return [];
        }
        $conferenceId = (int) $submission->conference_id;
        $settings = Settings::instance();
        $params = (array) ($check['params'] ?? []);
        $lookback = (int) ($params['lookback'] ?? $settings->get('treasury.usual_range.lookback', $conferenceId));
        $minWeeks = (int) ($params['min_weeks'] ?? $settings->get('treasury.usual_range.min_weeks', $conferenceId));
        $mads = (int) ($params['mad'] ?? $settings->get('treasury.usual_range.mad', $conferenceId));
        $ratio = max(2, (int) ($params['ratio'] ?? $settings->get('treasury.usual_range.ratio', $conferenceId)));
        $submission->loadMissing('period');
        $sabbath = GiverRows::sabbathOf($submission->period);
        if ($sabbath === null) {
            return [];
        }
        $labels = self::labels($definition);
        $out = [];
        foreach (TreasuryRollups::lines($definition, $answers) as $line) {
            if ($line['line'] !== TreasuryWeekTotal::LINE_FUND) {
                continue;
            }
            $amount = BigDecimal::of($line['amount']);
            $history = TreasuryWeekTotal::query()->where('church_id', $submission->church_id)->where('is_final', true)
                ->where('line', TreasuryWeekTotal::LINE_FUND)->where('fund_key', $line['fund_key'])
                ->where('sabbath_on', '<', $sabbath)->where('submission_id', '!=', $submission->id)
                ->orderByDesc('sabbath_on')->limit($lookback)->pluck('amount')->map(fn ($a) => BigDecimal::of((string) $a))->all();
            if (count($history) < $minWeeks) {
                continue;
            }
            $median = self::median($history);
            $mad = self::median(array_map(fn (BigDecimal $a) => $a->minus($median)->abs(), $history));
            $low = $median->minus($mad->multipliedBy($mads));
            $high = $median->plus($mad->multipliedBy($mads));
            $outside = $amount->isLessThan($low) || $amount->isGreaterThan($high);
            $far = $amount->isGreaterThan($median->multipliedBy($ratio))
                || $amount->multipliedBy($ratio)->isLessThan($median);
            if (! $outside || ! $far) {
                continue;
            }
            $low = $low->isNegative() ? BigDecimal::zero() : $low;
            $fund = $labels[$line['fund_key']] ?? $line['fund_key'];
            $out[] = [
                'id' => ($check['id'] ?? 'usual_range').'.'.$line['fund_key'],
                'code' => 'usual_range',
                'severity' => 'warning',
                'server' => true,
                'message' => __('cuc.treasury.usual_range', [
                    'fund' => $fund, 'amount' => TreasuryDocument::money((string) $amount->toScale(4)),
                    'low' => TreasuryDocument::money((string) $low->toScale(4, RoundingMode::HalfUp)),
                    'high' => TreasuryDocument::money((string) $high->toScale(4, RoundingMode::HalfUp)), 'weeks' => count($history),
                ]),
                'meta' => [
                    'fund' => $line['fund_key'], 'amount' => (string) $amount->toScale(4),
                    'median' => (string) $median->toScale(4, RoundingMode::HalfUp),
                    'low' => (string) $low->toScale(4, RoundingMode::HalfUp), 'high' => (string) $high->toScale(4, RoundingMode::HalfUp),
                    'weeks' => count($history),
                ],
            ];
        }

        return $out;
    }

    /** @param list<BigDecimal> $values */
    private static function median(array $values): BigDecimal
    {
        usort($values, fn (BigDecimal $a, BigDecimal $b) => $a->compareTo($b));
        $n = count($values);
        $mid = intdiv($n, 2);

        return $n % 2 === 1 ? $values[$mid] : $values[$mid - 1]->plus($values[$mid])->dividedBy(2, 4, RoundingMode::HalfUp);
    }

    /** @return array<string, string> fund key => column label */
    private static function labels(array $definition): array
    {
        $out = [];
        foreach ($definition['sections'] ?? [] as $section) {
            foreach ($section['columns'] ?? [] as $column) {
                if (isset($column['fund']['key'])) {
                    $label = $column['label'] ?? $column['key'];
                    $out[$column['fund']['key']] = is_array($label) ? (string) ($label['en'] ?? reset($label)) : (string) $label;
                }
            }
        }

        return $out;
    }
}
