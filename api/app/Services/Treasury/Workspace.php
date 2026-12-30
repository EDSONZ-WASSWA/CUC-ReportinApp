<?php

namespace App\Services\Treasury;

use App\Models\Attachment;
use App\Models\AuditedPeriod;
use App\Models\AuditFinding;
use App\Models\Church;
use App\Models\Period;
use App\Models\Submission;
use App\Models\SubmissionRevision;
use App\Models\TreasuryWeekTotal;
use App\Support\ConferenceClock;
use App\Support\FiscalCalendar;
use App\Support\Settings\Settings;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The Executive Treasurer's workspace (L309, read-only) and the auditor's views of their churches
 * (L310.6): weekly reports per church and Sabbath, the ledgers, trust against local, remittances,
 * the reconciliation, the exceptions list, trends, statements and the audit report. Sums are SQL
 * sums of DECIMAL(20,4) columns or brick/math, returned as 4-place strings. No giver names.
 */
final class Workspace
{
    /** B9: the weekly report's check ids counted as exception types; any other warning is `check_warning`. */
    private const CHECK_TYPES = [
        'receipts_repeated' => 'receipts_repeated',
        'receipts_gap_within' => 'receipts_gap',
        'receipts_follow_on' => 'receipts_gap',
        'declaration_vs_cash_book' => 'declaration_mismatch',
    ];

    /** @return array{0: string, 1: string} the [from, to] asked for, default the fiscal year to today */
    public static function window(int $conferenceId, ?string $from, ?string $to): array
    {
        $today = ConferenceClock::today($conferenceId);

        return [$from ?? FiscalCalendar::yearStart($today, $conferenceId)->toDateString(), $to ?? $today];
    }

    /** @return Collection<int, Church> the churches in view: one church, a district's, or all */
    public static function churches(?array $only, ?int $district, ?int $church): Collection
    {
        return Church::query()->with('district:id,name')
            ->when($only !== null, fn ($q) => $q->whereIn('id', $only))
            ->when($district !== null, fn ($q) => $q->where('district_id', $district))
            ->when($church !== null, fn ($q) => $q->whereKey($church))
            ->orderBy('name')->get(['id', 'conference_id', 'name', 'district_id', 'treasury_live_from']);
    }

    /**
     * One row per church and Sabbath with a weekly report (drafts with no figures, L199), newest
     * first, each with its number of exceptions. `not_sent` lists the Sabbaths with no report.
     *
     * @return list<array<string, mixed>>
     */
    public static function weekly(Collection $churches, string $from, string $to, ?string $status): array
    {
        $weeks = self::weeks($churches, $from, $to);
        if ($status === 'not_sent') {
            $currency = self::currencyOf($churches);

            return array_map(fn (array $e) => [
                'church' => $e['church'], 'district' => $e['district'], 'sabbath' => $e['sabbath'], 'submission_id' => null,
                'status' => 'not_sent', 'sent_by' => null, 'sent_at' => null, 'finalised_at' => null, 'deposit_slip_missing' => null,
                'total' => null, 'currency' => $currency, 'exceptions' => 0,
            ], self::notSent($churches, $from, $to, $weeks));
        }
        $counts = collect(self::weekExceptions($churches, $weeks, null))->countBy('submission_id');
        $out = [];
        foreach ($weeks as $week) {
            if ($status !== null && $status !== $week['status']) {
                continue;
            }
            $out[] = self::shown($week) + ['exceptions' => (int) ($counts[$week['submission_id']] ?? 0)];
        }

        return $out;
    }

    /**
     * The exceptions list (L305.5, L306, L309): the warnings a sent week carries, typed by B9;
     * weeks with no slip or a late banking; and Sabbaths with no report sent.
     *
     * @return list<array<string, mixed>>
     */
    public static function exceptions(Collection $churches, string $from, string $to, ?array $types): array
    {
        $weeks = self::weeks($churches, $from, $to);
        $out = self::weekExceptions($churches, $weeks, $types);
        if ($types === null || in_array('not_sent', $types, true)) {
            array_push($out, ...self::notSent($churches, $from, $to, $weeks));
        }

        return $out;
    }

    /**
     * Per fund (rows) by month (columns), or per church (rows) by fund (columns), of the final weeks.
     *
     * @param  list<int>  $churchIds
     */
    public static function ledger(array $churchIds, string $from, string $to, string $by, int $conferenceId): array
    {
        $funds = TreasuryRollups::funds($conferenceId);
        $base = fn () => TreasuryWeekTotal::query()->where('is_final', true)->where('line', TreasuryWeekTotal::LINE_FUND)
            ->whereIn('church_id', $churchIds)->whereBetween('sabbath_on', [$from, $to]);
        $fmt = fn (BigDecimal $v) => (string) $v->toScale(4);
        $sum = fn (array $values) => array_reduce($values, fn (BigDecimal $c, BigDecimal $v) => $c->plus($v), BigDecimal::zero());
        if ($by === 'church') {
            $sums = $base()->selectRaw('church_id, fund_key, kind, sum(amount) as total')->groupBy('church_id', 'fund_key', 'kind')->get();
            $kinds = $sums->pluck('kind', 'fund_key')->all();
            // A fund appears when it is not zero in the range.
            $keys = TreasuryRollups::order($sums->filter(fn ($s) => ! BigDecimal::of((string) $s->total)->isZero())
                ->pluck('fund_key')->map(fn ($k) => (string) $k)->all(), $funds);
            $sums = $sums->filter(fn ($s) => in_array((string) $s->fund_key, $keys, true));
            $churches = Church::query()->withTrashed()->with('district:id,name')->whereIn('id', $sums->pluck('church_id')->unique()->all())
                ->get(['id', 'name', 'district_id'])->sortBy(fn (Church $c) => [(string) $c->district?->name, $c->name])->values();
            $totals = array_fill_keys($keys, BigDecimal::zero());
            $rows = [];
            foreach ($churches as $church) {
                $cells = array_fill_keys($keys, BigDecimal::zero());
                foreach ($sums->where('church_id', $church->id) as $s) {
                    $cells[(string) $s->fund_key] = $cells[(string) $s->fund_key]->plus((string) $s->total);
                    $totals[(string) $s->fund_key] = $totals[(string) $s->fund_key]->plus((string) $s->total);
                }
                $rows[] = [
                    'church' => ['id' => $church->id, 'name' => $church->name],
                    'district' => $church->district ? ['id' => $church->district->id, 'name' => $church->district->name] : null,
                    'funds' => array_map($fmt, $cells), 'total' => $fmt($sum($cells)),
                ];
            }

            return [
                'by' => 'church',
                'funds' => array_map(fn ($k) => ['fund' => $k, 'kind' => (string) ($kinds[$k] ?? 'local'), 'label' => TreasuryRollups::label($k, $funds)], $keys),
                'rows' => $rows,
                'totals' => ['funds' => array_map($fmt, $totals), 'total' => $fmt($sum($totals))],
            ];
        }
        $sums = $base()->selectRaw("fund_key, kind, date_format(sabbath_on, '%Y-%m') as ym, sum(amount) as total")->groupBy('fund_key', 'kind', 'ym')->get();
        $months = array_map(fn ($b) => $b[0], self::buckets($from, $to, 'month'));
        $columnTotals = array_fill_keys($months, BigDecimal::zero());
        $byFund = [];
        foreach ($sums as $s) {
            $key = (string) $s->fund_key;
            $ym = (string) $s->ym;
            $byFund[$key] ??= ['kind' => (string) $s->kind, 'months' => array_fill_keys($months, BigDecimal::zero())];
            if (isset($byFund[$key]['months'][$ym])) {
                $byFund[$key]['months'][$ym] = $byFund[$key]['months'][$ym]->plus((string) $s->total);
                $columnTotals[$ym] = $columnTotals[$ym]->plus((string) $s->total);
            }
        }
        $rows = [];
        foreach (TreasuryRollups::order(array_keys($byFund), $funds) as $key) {
            $cells = $byFund[$key]['months'];
            if ($sum($cells)->isZero()) {
                continue; // a fund appears when it is not zero in the range
            }
            $rows[] = [
                'fund' => $key, 'kind' => $byFund[$key]['kind'], 'label' => TreasuryRollups::label($key, $funds),
                'months' => array_map($fmt, $cells), 'total' => $fmt($sum($cells)),
            ];
        }

        return [
            'by' => 'fund', 'months' => $months, 'rows' => $rows,
            'totals' => ['months' => array_map($fmt, $columnTotals), 'total' => $fmt($sum($columnTotals))],
        ];
    }

    /**
     * Trust, the combined groups' two shares and local, per month of the range.
     *
     * @param  list<int>  $churchIds
     */
    public static function trustLocal(array $churchIds, string $from, string $to): array
    {
        $sums = TreasuryWeekTotal::query()->where('is_final', true)->whereIn('church_id', $churchIds)->whereBetween('sabbath_on', [$from, $to])
            ->selectRaw("date_format(sabbath_on, '%Y-%m') as ym, line, kind, sum(amount) as amount, sum(remitted) as remitted, sum(retained) as retained")
            ->groupBy('ym', 'line', 'kind')->get();
        $zero = fn () => ['trust' => BigDecimal::zero(), 'combined_remitted' => BigDecimal::zero(), 'combined_local' => BigDecimal::zero(), 'local' => BigDecimal::zero()];
        $months = [];
        foreach (self::buckets($from, $to, 'month') as [$label, $f, $t]) {
            $months[$label] = ['from' => $f, 'to' => $t] + $zero();
        }
        $all = $zero();
        foreach ($sums as $s) {
            $ym = (string) $s->ym;
            if (! isset($months[$ym])) {
                continue;
            }
            $add = match (true) {
                $s->line === TreasuryWeekTotal::LINE_GROUP => ['combined_remitted' => (string) $s->remitted, 'combined_local' => (string) $s->retained],
                $s->kind === 'trust' => ['trust' => (string) $s->amount],
                $s->kind === 'local' => ['local' => (string) $s->amount],
                default => [],
            };
            foreach ($add as $k => $v) {
                $months[$ym][$k] = $months[$ym][$k]->plus($v);
                $all[$k] = $all[$k]->plus($v);
            }
        }
        $shape = function (array $m): array {
            $remitted = $m['trust']->plus($m['combined_remitted']);
            $retained = $m['combined_local']->plus($m['local']);

            return array_map(fn (BigDecimal $v) => (string) $v->toScale(4), [
                'trust' => $m['trust'], 'combined_remitted' => $m['combined_remitted'], 'combined_local' => $m['combined_local'], 'local' => $m['local'],
                'remitted' => $remitted, 'retained' => $retained, 'total' => $remitted->plus($retained),
            ]);
        };
        $data = [];
        foreach ($months as $label => $m) {
            $data[] = ['month' => $label, 'from' => $m['from'], 'to' => $m['to']] + $shape($m);
        }

        return ['data' => $data, 'totals' => $shape($all)];
    }

    /**
     * Per church and month with a final week: what is due to the conference (the remitted measure)
     * and the part whose weeks have an Official Use record (L305.4). Records only (D12).
     *
     * @return array{data: list<array<string, mixed>>, totals: array<string, string>}
     */
    public static function remittances(Collection $churches, string $from, string $to): array
    {
        $byChurch = $churches->keyBy('id');
        $weeks = TreasuryRollups::shareLines(TreasuryWeekTotal::query()->where('is_final', true)
            ->whereIn('church_id', $churches->pluck('id')->all())->whereBetween('sabbath_on', [$from, $to]))
            ->selectRaw("church_id, submission_id, date_format(sabbath_on, '%Y-%m') as ym, sum(remitted) as due")
            ->groupBy('church_id', 'submission_id', 'ym')->get();
        $receipts = Submission::query()->whereIn('id', $weeks->pluck('submission_id')->unique()->all())->get(['id', 'conference_receipt'])
            ->mapWithKeys(fn (Submission $s) => [$s->id => is_array($s->conference_receipt) ? (string) ($s->conference_receipt['receipt_no'] ?? '') : null]);
        $rows = [];
        $all = ['due' => BigDecimal::zero(), 'received' => BigDecimal::zero()];
        foreach ($weeks as $w) {
            $key = $w->church_id.'|'.$w->ym;
            $rows[$key] ??= ['church_id' => (int) $w->church_id, 'month' => (string) $w->ym, 'weeks_final' => 0, 'due' => BigDecimal::zero(),
                'received_weeks' => 0, 'received' => BigDecimal::zero(), 'receipts' => []];
            $rows[$key]['weeks_final']++;
            $rows[$key]['due'] = $rows[$key]['due']->plus((string) $w->due);
            $all['due'] = $all['due']->plus((string) $w->due);
            $receipt = $receipts[(int) $w->submission_id] ?? null;
            if ($receipt !== null) {
                $rows[$key]['received_weeks']++;
                $rows[$key]['received'] = $rows[$key]['received']->plus((string) $w->due);
                $all['received'] = $all['received']->plus((string) $w->due);
                if ($receipt !== '') {
                    $rows[$key]['receipts'][] = $receipt;
                }
            }
        }
        $data = [];
        foreach ($rows as $row) {
            $church = $byChurch[$row['church_id']] ?? null;
            sort($row['receipts']);
            $data[] = [
                'church' => ['id' => $row['church_id'], 'name' => $church?->name],
                'district' => $church?->district ? ['id' => $church->district->id, 'name' => $church->district->name] : null,
                'month' => $row['month'], 'weeks_final' => $row['weeks_final'], 'due' => (string) $row['due']->toScale(4),
                'received_weeks' => $row['received_weeks'], 'received' => (string) $row['received']->toScale(4),
                'outstanding' => (string) $row['due']->minus($row['received'])->toScale(4), 'receipts' => $row['receipts'],
            ];
        }
        usort($data, fn ($a, $b) => [$b['month'], (string) $a['church']['name']] <=> [$a['month'], (string) $b['church']['name']]);

        return ['data' => $data, 'totals' => [
            'due' => (string) $all['due']->toScale(4), 'received' => (string) $all['received']->toScale(4),
            'outstanding' => (string) $all['due']->minus($all['received'])->toScale(4),
        ]];
    }

    /**
     * Per sent or final week of one church: the cash book total, the declaration's total (the field
     * named by `treasury.declaration_total`, B8) and the slips' total, with the differences.
     *
     * @return list<array<string, mixed>>
     */
    public static function reconciliation(Church $church, string $from, string $to): array
    {
        $formIds = TreasuryAccess::treasuryFormIds();
        if ($formIds === []) {
            return [];
        }
        $field = (string) Settings::instance()->get('treasury.declaration_total', (int) $church->conference_id);
        $reports = Submission::query()->with(['period', 'formVersion:id,definition'])->whereIn('form_id', $formIds)->where('church_id', $church->id)
            ->where('status', 'submitted')
            ->whereHas('period', fn ($p) => $p->where('cycle', 'weekly')->where('ends_on', '>=', $from)->where('starts_on', '<=', $to))
            ->get(['id', 'form_version_id', 'period_id', 'church_id', 'status', 'finalised_at', 'answers']);
        $slips = self::slipsOf($reports);
        $fmt = fn (?BigDecimal $v) => $v === null ? null : (string) $v->toScale(4);
        $rows = [];
        foreach ($reports as $report) {
            $definition = (array) ($report->formVersion?->definition ?? []);
            $answers = (array) ($report->answers ?? []);
            $cashBook = BigDecimal::zero();
            foreach (TreasuryRollups::lines($definition, $answers) as $line) {
                if ($line['line'] === TreasuryWeekTotal::LINE_FUND) {
                    $cashBook = $cashBook->plus((string) $line['amount']);
                }
            }
            $declaration = self::fieldValue($definition, $answers, $field);
            $fields = SignOffRequirements::slipFields($definition);
            $mine = $slips->get($report->id, collect())->whereIn('field_key', $fields);
            $slipTotal = $mine->reduce(fn (BigDecimal $c, Attachment $a) => $c->plus((string) ($a->amount ?? '0')), BigDecimal::zero());
            $rows[] = [
                'sabbath' => GiverRows::sabbathOf($report->period), 'submission_id' => $report->id,
                'status' => $report->finalised_at !== null ? 'final' : 'sent',
                'cash_book' => $fmt($cashBook), 'declaration' => $fmt($declaration), 'slips' => $fmt($slipTotal), 'slips_count' => $mine->count(),
                'cash_book_less_declaration' => $fmt($declaration === null ? null : $cashBook->minus($declaration)),
                'declaration_less_slips' => $fmt($declaration === null ? null : $declaration->minus($slipTotal)),
                'cash_book_less_slips' => $fmt($cashBook->minus($slipTotal)),
            ];
        }
        usort($rows, fn ($a, $b) => strcmp((string) $b['sabbath'], (string) $a['sabbath']));

        return $rows;
    }

    /**
     * Per bucket (month or quarter) and fund: the final weeks' total against the same dates a year before.
     *
     * @param  list<int>  $churchIds
     * @return list<array<string, mixed>>
     */
    public static function trends(array $churchIds, string $from, string $to, string $by, int $conferenceId): array
    {
        $funds = TreasuryRollups::funds($conferenceId);
        $sums = fn (string $f, string $t) => TreasuryWeekTotal::query()->where('is_final', true)->where('line', TreasuryWeekTotal::LINE_FUND)
            ->whereIn('church_id', $churchIds)->whereBetween('sabbath_on', [$f, $t])
            ->selectRaw('fund_key, kind, sum(amount) as total')->groupBy('fund_key', 'kind')->get()->keyBy('fund_key');
        $out = [];
        foreach (self::buckets($from, $to, $by) as [$label, $f, $t]) {
            $now = $sums($f, $t);
            $before = $sums(CarbonImmutable::parse($f)->subYearNoOverflow()->toDateString(), CarbonImmutable::parse($t)->subYearNoOverflow()->toDateString());
            $keys = TreasuryRollups::order([...$now->keys()->map(fn ($k) => (string) $k)->all(), ...$before->keys()->map(fn ($k) => (string) $k)->all()], $funds);
            foreach ($keys as $key) {
                $amount = BigDecimal::of((string) ($now[$key]->total ?? '0'));
                $previous = BigDecimal::of((string) ($before[$key]->total ?? '0'));
                $change = $amount->minus($previous);
                if ($amount->isZero() && $previous->isZero()) {
                    continue;
                }
                $out[] = [
                    'period' => $label, 'from' => $f, 'to' => $t, 'fund' => $key,
                    'kind' => (string) ($now[$key]->kind ?? $before[$key]->kind ?? 'local'), 'label' => TreasuryRollups::label($key, $funds),
                    'amount' => (string) $amount->toScale(4), 'previous' => (string) $previous->toScale(4), 'change' => (string) $change->toScale(4),
                    'change_pct' => $previous->isZero() ? null : (string) $change->multipliedBy(100)->dividedBy($previous, 2, RoundingMode::HalfUp),
                ];
            }
        }

        return $out;
    }

    /** A church's statement for a monthly, quarterly or annual period: its final weeks, per fund. */
    public static function statement(Church $church, Period $period): array
    {
        $conferenceId = (int) $church->conference_id;
        $funds = TreasuryRollups::funds($conferenceId);
        $from = $period->starts_on->toDateString();
        $to = $period->ends_on->toDateString();
        $lines = TreasuryWeekTotal::query()->where('is_final', true)->where('church_id', $church->id)->whereBetween('sabbath_on', [$from, $to])
            ->orderBy('sabbath_on')->get(['submission_id', 'sabbath_on', 'line', 'fund_key', 'kind', 'amount', 'remitted', 'retained']);
        $receipts = Submission::query()->whereIn('id', $lines->pluck('submission_id')->unique()->all())->get(['id', 'conference_receipt'])
            ->mapWithKeys(fn (Submission $s) => [$s->id => is_array($s->conference_receipt) ? ($s->conference_receipt['receipt_no'] ?? null) : null]);
        $fundLines = $lines->where('line', TreasuryWeekTotal::LINE_FUND);
        // A fund column appears when it is not zero in the period.
        $keys = TreasuryRollups::order($fundLines->groupBy('fund_key')
            ->filter(fn ($group) => ! $group->reduce(fn (BigDecimal $c, $l) => $c->plus((string) $l->amount), BigDecimal::zero())->isZero())
            ->keys()->map(fn ($k) => (string) $k)->all(), $funds);
        $kinds = $fundLines->pluck('kind', 'fund_key')->all();
        $zero = fn () => array_fill_keys($keys, BigDecimal::zero());
        $totals = ['funds' => $zero(), 'total' => BigDecimal::zero(), 'remitted' => BigDecimal::zero(), 'retained' => BigDecimal::zero(), 'received' => BigDecimal::zero()];
        $weeks = [];
        foreach ($lines->groupBy('submission_id') as $submissionId => $rows) {
            $week = ['funds' => $zero(), 'total' => BigDecimal::zero(), 'remitted' => BigDecimal::zero(), 'retained' => BigDecimal::zero()];
            foreach ($rows as $line) {
                if ($line->line === TreasuryWeekTotal::LINE_FUND) {
                    if (isset($week['funds'][(string) $line->fund_key])) {
                        $week['funds'][(string) $line->fund_key] = $week['funds'][(string) $line->fund_key]->plus((string) $line->amount);
                    }
                    $week['total'] = $week['total']->plus((string) $line->amount);
                }
                // The remitted and local shares, once: non-combined fund lines and the group lines (L307).
                if ($line->line === TreasuryWeekTotal::LINE_GROUP || $line->kind !== 'combined') {
                    $week['remitted'] = $week['remitted']->plus((string) $line->remitted);
                    $week['retained'] = $week['retained']->plus((string) $line->retained);
                }
            }
            $receipt = $receipts[(int) $submissionId] ?? null;
            foreach ($keys as $k) {
                $totals['funds'][$k] = $totals['funds'][$k]->plus($week['funds'][$k]);
            }
            foreach (['total', 'remitted', 'retained'] as $k) {
                $totals[$k] = $totals[$k]->plus($week[$k]);
            }
            if ($receipt !== null) {
                $totals['received'] = $totals['received']->plus($week['remitted']);
            }
            $weeks[] = [
                'sabbath' => $rows->first()->sabbath_on->toDateString(), 'submission_id' => (int) $submissionId,
                'funds' => array_map(fn (BigDecimal $v) => (string) $v->toScale(4), $week['funds']),
                'total' => (string) $week['total']->toScale(4), 'remitted' => (string) $week['remitted']->toScale(4),
                'retained' => (string) $week['retained']->toScale(4), 'receipt_no' => $receipt === null ? null : (string) $receipt,
            ];
        }
        $fmt = fn (BigDecimal $v) => (string) $v->toScale(4);
        $shownTotals = ['funds' => array_map($fmt, $totals['funds']), 'total' => $fmt($totals['total']), 'remitted' => $fmt($totals['remitted']),
            'retained' => $fmt($totals['retained']), 'received' => $fmt($totals['received'])];
        $church->loadMissing('district');
        $meta = [
            'church' => ['id' => $church->id, 'name' => $church->name],
            'district' => $church->district ? ['id' => $church->district->id, 'name' => $church->district->name] : null,
            'period' => ['id' => $period->id, 'label' => $period->label], 'from' => $from, 'to' => $to,
            'weeks_final' => count($weeks), 'weeks_expected' => RollupFill::sabbaths($from, $to),
        ];
        $t = fn (string $k, array $r = []) => __('cuc.treasury.'.$k, $r);
        $money = fn (string $v) => TreasuryDocument::money($v);
        $document = TreasuryDocument::make($conferenceId, $t('statement_title'), [
            $t('church').': '.$church->name, $t('district').': '.($church->district?->name ?? ''),
            $t('period_line', ['period' => $period->label]), $t('weeks_line', ['final' => $meta['weeks_final'], 'expected' => $meta['weeks_expected']]),
        ], [[
            'head' => [$t('sabbath'), ...array_map(fn ($k) => TreasuryRollups::label($k, $funds), $keys), $t('total'), $t('remitted'), $t('retained'), $t('receipt_no')],
            'align' => ['left', ...array_fill(0, count($keys), 'right'), 'right', 'right', 'right', 'left'],
            'rows' => array_map(fn ($w) => [
                CarbonImmutable::parse($w['sabbath'])->format('j M Y'), ...array_map($money, array_values($w['funds'])),
                $money($w['total']), $money($w['remitted']), $money($w['retained']), (string) ($w['receipt_no'] ?? ''),
            ], $weeks),
            'foot' => [$t('total'), ...array_map($money, array_values($shownTotals['funds'])), $money($shownTotals['total']),
                $money($shownTotals['remitted']), $money($shownTotals['retained']), ''],
            'empty' => $t('none'),
        ]], 'landscape');

        return [
            'weeks' => $weeks,
            'funds' => array_map(fn ($k) => ['fund' => $k, 'kind' => (string) ($kinds[$k] ?? 'local'), 'label' => TreasuryRollups::label($k, $funds)], $keys),
            'totals' => $shownTotals, 'document' => $document, 'meta' => $meta, 'currency' => TreasuryRollups::currency($conferenceId),
        ];
    }

    /**
     * The audit report (L310.6) of a church's month or quarter: its exceptions and the findings on its
     * reports with their outcomes. Cells, never givers' names (a giver cell prints "(giver)").
     *
     * @return array{document: array, meta: array{exceptions: int, findings: int}, giving: list<array{0: Submission, 1: int}>}
     */
    public static function auditReport(Church $church, Period $period): array
    {
        $conferenceId = (int) $church->conference_id;
        $from = $period->starts_on->toDateString();
        $to = $period->ends_on->toDateString();
        $t = fn (string $k, array $r = []) => __('cuc.treasury.'.$k, $r);
        $day = fn (?string $d) => $d === null ? '' : CarbonImmutable::parse($d)->format('j M Y');
        $days = (int) Settings::instance()->get('treasury.banking_days', $conferenceId);
        $churches = self::churches(null, null, (int) $church->id);
        $weeks = self::weeks($churches, $from, $to);
        $exceptions = self::weekExceptions($churches, $weeks, null);
        array_push($exceptions, ...self::notSent($churches, $from, $to, $weeks));
        usort($exceptions, fn ($a, $b) => [$a['sabbath'], $a['type']] <=> [$b['sabbath'], $b['type']]);
        $findings = AuditFinding::query()->with(['submission' => fn ($q) => $q->with(['period', 'formVersion'])])->where('church_id', $church->id)->orderBy('id')->get()
            ->filter(function (AuditFinding $f) use ($from, $to) {
                $sabbath = $f->submission?->period ? GiverRows::sabbathOf($f->submission->period) : null;

                return $sabbath !== null && $sabbath >= $from && $sabbath <= $to;
            })->values();
        $mark = AuditedPeriod::query()->with('auditor:id,name')->where('church_id', $church->id)->where('period_id', $period->id)->first();
        // A giver cell's value is a person: printed as "(giver)", never the name (D2).
        $value = fn (mixed $v) => match (true) {
            is_array($v) => $t('giver_cell'),
            $v === null => '',
            is_float($v) => TreasuryDocument::money(GiverRows::decimal($v)),
            default => (string) $v,
        };
        $church->loadMissing('district');
        $lines = [
            $t('church').': '.$church->name, $t('district').': '.($church->district?->name ?? ''),
            $t('period_line', ['period' => $period->label]),
            $t('weeks_line', ['final' => collect($weeks)->where('status', 'final')->count(), 'expected' => RollupFill::sabbaths($from, $to)]),
        ];
        if ($mark !== null) {
            $lines[] = $t('audited_line', ['name' => (string) $mark->auditor?->name, 'date' => (string) $mark->audited_at?->format('j M Y')]);
        }
        $document = TreasuryDocument::make($conferenceId, $t('audit_report_title'), $lines, [
            [
                'caption' => $t('exceptions'),
                'head' => [$t('sabbath'), $t('type'), $t('detail')],
                'align' => ['left', 'left', 'left'],
                'rows' => array_map(fn ($e) => [
                    $day($e['sabbath']), $t('exception_'.$e['type'], ['days' => $days]),
                    trim(implode(' · ', array_filter([
                        $e['detail']['check'] ?? null,
                        isset($e['detail']['banking_date']) ? $day($e['detail']['banking_date']) : null,
                        $e['acknowledged_note'] ?? null,
                    ]))),
                ], $exceptions),
                'empty' => $t('none'),
            ],
            [
                'caption' => $t('findings'),
                'head' => [$t('sabbath'), $t('reference'), $t('cell'), $t('note'), $t('correction'), $t('status'), $t('outcome'), $t('answer')],
                'align' => array_fill(0, 8, 'left'),
                'rows' => $findings->map(fn (AuditFinding $f) => [
                    // L336.8: the row's place now, never its id.
                    $day(GiverRows::sabbathOf($f->submission->period)), (string) $f->submission->reference_no, FindingPaths::printed((array) ($f->submission->answers ?? []), $f->path, $t('row_removed')), (string) $f->note,
                    is_array($f->correction) ? $value($f->correction['old'] ?? null).' → '.$value($f->correction['new'] ?? null) : '',
                    $t('finding_'.$f->status), $f->outcome === null ? '' : AuditWork::outcomeWords($f),
                    $f->answer_response === null ? '' : trim($t('response_'.$f->answer_response).' '.(string) $f->answer_note),
                ])->all(),
                'empty' => $t('none'),
            ],
        ]);

        // L319.8 (D2, L315.3): the reports whose giver-row corrections the PDF prints, for the reader's giving.view.
        $giving = [];
        foreach ($findings as $f) {
            if (is_array($f->correction) && $f->submission !== null && AuditWork::isGivingPath($f, (string) ($f->correction['path'] ?? ''))) {
                $giving[$f->submission_id] = [$f->submission, ($giving[$f->submission_id][1] ?? 0) + 1];
            }
        }

        return ['document' => $document, 'meta' => ['exceptions' => count($exceptions), 'findings' => $findings->count()], 'giving' => array_values($giving)];
    }

    /**
     * Calendar buckets of a range, clipped to it: months, quarters, years, or one per Sabbath.
     *
     * @return list<array{0: string, 1: string, 2: string}> [label, from, to]
     */
    public static function buckets(string $from, string $to, string $by): array
    {
        $out = [];
        $cursor = CarbonImmutable::parse($from);
        $end = CarbonImmutable::parse($to);
        if ($by === 'week') {
            $saturday = $cursor->dayOfWeek === 6 ? $cursor : $cursor->next(CarbonImmutable::SATURDAY);
            for (; $saturday->lessThanOrEqualTo($end); $saturday = $saturday->addWeek()) {
                $start = $saturday->subDays(6);
                $out[] = [$saturday->toDateString(), ($start->lessThan($cursor) ? $cursor : $start)->toDateString(), $saturday->toDateString()];
            }

            return $out;
        }
        while ($cursor->lessThanOrEqualTo($end)) {
            $bucketEnd = match ($by) {
                'quarter' => $cursor->lastOfQuarter(),
                'year' => $cursor->endOfYear()->startOfDay(),
                default => $cursor->endOfMonth()->startOfDay(),
            };
            $bucketEnd = $bucketEnd->greaterThan($end) ? $end : $bucketEnd;
            $label = match ($by) {
                'quarter' => $cursor->format('Y').'-Q'.$cursor->quarter,
                'year' => $cursor->format('Y'),
                default => $cursor->format('Y-m'),
            };
            $out[] = [$label, $cursor->toDateString(), $bucketEnd->toDateString()];
            $cursor = $bucketEnd->addDay();
        }

        return $out;
    }

    /**
     * The weekly reports of the churches in [from, to], newest first, loaded in a few queries:
     * the rows the lists show, with `_slips`, `_warnings` and `_notes` for the exceptions.
     *
     * @return list<array<string, mixed>>
     */
    private static function weeks(Collection $churches, string $from, string $to): array
    {
        $formIds = TreasuryAccess::treasuryFormIds();
        if ($formIds === [] || $churches->isEmpty()) {
            return [];
        }
        $submissions = Submission::query()->with(['period', 'submitter:id,name', 'formVersion:id,definition'])
            ->whereIn('form_id', $formIds)->whereIn('church_id', $churches->pluck('id')->all())
            ->whereHas('period', fn ($p) => $p->where('cycle', 'weekly')->where('ends_on', '>=', $from)->where('starts_on', '<=', $to))
            ->get(['id', 'conference_id', 'form_id', 'form_version_id', 'period_id', 'church_id', 'district_id', 'status', 'submitted_by', 'submitted_at', 'finalised_at']);
        if ($submissions->isEmpty()) {
            return [];
        }
        $ids = $submissions->pluck('id')->all();
        $totals = TreasuryWeekTotal::query()->whereIn('submission_id', $ids)->where('is_final', true)->where('line', TreasuryWeekTotal::LINE_FUND)
            ->selectRaw('submission_id, sum(amount) as total')->groupBy('submission_id')->pluck('total', 'submission_id');
        $slips = self::slipsOf($submissions);
        // The warnings of each report's latest send or edit, without loading its answers.
        $warnings = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $revisions = SubmissionRevision::query()->whereIn('submission_id', $chunk)->whereIn('action', ['submit', 'resubmit', 'edit'])
                ->selectRaw('submission_id, version, json_extract(snapshot, \'$.warnings\') as w, json_extract(snapshot, \'$.warning_notes\') as n')
                ->orderBy('version')->get();
            foreach ($revisions as $r) {
                $warnings[(int) $r->submission_id] = [
                    'list' => array_values(array_filter((array) json_decode((string) $r->w, true), 'is_array')),
                    'notes' => array_filter((array) json_decode((string) $r->n, true), 'is_string'),
                ];
            }
        }
        $byChurch = $churches->keyBy('id');
        $currency = self::currencyOf($churches);
        $rows = [];
        foreach ($submissions as $s) {
            $state = match (true) {
                $s->status === 'draft' => 'draft',
                $s->status === 'returned' => 'returned',
                $s->finalised_at !== null => 'final',
                default => 'sent',
            };
            $church = $byChurch[$s->church_id];
            $draft = $state === 'draft';
            $fields = SignOffRequirements::slipFields((array) ($s->formVersion?->definition ?? []));
            $mine = $slips->get($s->id, collect())->whereIn('field_key', $fields);
            $rows[] = [
                'church' => ['id' => $church->id, 'name' => $church->name], 'district' => $church->district ? ['id' => $church->district->id, 'name' => $church->district->name] : null,
                'sabbath' => GiverRows::sabbathOf($s->period), 'submission_id' => $s->id, 'status' => $state,
                'sent_by' => $draft || $s->submitter === null ? null : ['id' => $s->submitter->id, 'name' => $s->submitter->name],
                'sent_at' => $draft ? null : $s->submitted_at?->toIso8601String(), 'finalised_at' => $s->finalised_at?->toIso8601String(),
                'deposit_slip_missing' => $draft ? null : collect($fields)->contains(fn ($f) => ! $mine->contains('field_key', $f)),
                // L315.5.5: a total only for a final week.
                'total' => $state !== 'final' || ! isset($totals[$s->id]) ? null : (string) BigDecimal::of((string) $totals[$s->id])->toScale(4),
                'currency' => $currency,
                '_slips' => $mine->sortBy(fn (Attachment $a) => $a->banking_date?->toDateString() ?? '9999-12-31')->values(),
                '_warnings' => $warnings[$s->id]['list'] ?? [], '_notes' => $warnings[$s->id]['notes'] ?? [],
            ];
        }
        usort($rows, fn ($a, $b) => [$b['sabbath'], $a['church']['name']] <=> [$a['sabbath'], $b['church']['name']]);

        return $rows;
    }

    /** @return list<array<string, mixed>> the exceptions of the sent weeks (not `not_sent`) */
    private static function weekExceptions(Collection $churches, array $weeks, ?array $types): array
    {
        $conferenceId = self::conferenceOf($churches);
        $days = (int) Settings::instance()->get('treasury.banking_days', $conferenceId);
        $today = ConferenceClock::today($conferenceId);
        $want = fn (string $t) => $types === null || in_array($t, $types, true);
        $out = [];
        foreach ($weeks as $week) {
            if (! in_array($week['status'], ['sent', 'final'], true)) {
                continue;
            }
            foreach ($week['_warnings'] as $warning) {
                $id = (string) ($warning['id'] ?? '');
                if (($warning['severity'] ?? 'warning') !== 'warning' || $id === '') {
                    continue;
                }
                $unusual = str_starts_with($id, 'usual_range');
                $type = $unusual ? 'unusual_amount' : (self::CHECK_TYPES[$id] ?? 'check_warning');
                if ($want($type)) {
                    $detail = ['check' => $id] + ($unusual && str_contains($id, '.') ? ['fund' => substr($id, strpos($id, '.') + 1)] : []);
                    $out[] = self::exception($type, $week, $detail, $week['_notes'][$id] ?? null);
                }
            }
            $late = CarbonImmutable::parse((string) $week['sabbath'])->addDays($days)->toDateString();
            $slips = $week['_slips'];
            if ($slips->isEmpty() && $want('slip_missing') && $today > $late) {
                $out[] = self::exception('slip_missing', $week, ['banking_days' => $days]);
            }
            $first = $slips->first()?->banking_date?->toDateString();
            if ($want('late_banking') && ($first !== null ? $first > $late : $today > $late)) {
                $out[] = self::exception('late_banking', $week, ['banking_date' => $first, 'banking_days' => $days]);
            }
        }

        return $out;
    }

    /**
     * Sabbaths whose weekly period is past its due date with no sent report: from the church's
     * `treasury_live_from`, or from its first sent weekly report when it has none.
     *
     * @return list<array<string, mixed>>
     */
    private static function notSent(Collection $churches, string $from, string $to, array $weeks): array
    {
        $formIds = TreasuryAccess::treasuryFormIds();
        if ($formIds === [] || $churches->isEmpty()) {
            return [];
        }
        $today = ConferenceClock::today(self::conferenceOf($churches));
        $present = collect($weeks)->filter(fn ($w) => in_array($w['status'], ['sent', 'final', 'returned'], true))
            ->map(fn ($w) => $w['church']['id'].'|'.$w['sabbath'])->flip();
        $unset = $churches->filter(fn (Church $c) => $c->treasury_live_from === null)->pluck('id')->all();
        $first = $unset === [] ? collect() : Submission::query()->join('periods', 'periods.id', '=', 'submissions.period_id')
            ->where('periods.cycle', 'weekly')->whereIn('submissions.form_id', $formIds)->whereIn('submissions.church_id', $unset)
            ->whereNotNull('submissions.first_submitted_at')->groupBy('submissions.church_id')
            ->selectRaw('submissions.church_id as church_id, min(periods.starts_on) as first')->pluck('first', 'church_id');
        $periods = Period::query()->where('cycle', 'weekly')->where('starts_on', '>=', $from)->where('ends_on', '<=', min($to, $today))->orderBy('starts_on')->get();
        $out = [];
        foreach ($churches as $church) {
            $start = $church->treasury_live_from?->toDateString() ?? (isset($first[$church->id]) ? substr((string) $first[$church->id], 0, 10) : null);
            if ($start === null) {
                continue;
            }
            foreach ($periods as $period) {
                $sabbath = GiverRows::sabbathOf($period);
                if ($sabbath === null || $sabbath < $start || ($period->due_on !== null && $period->due_on->toDateString() >= $today)
                    || $present->has($church->id.'|'.$sabbath)) {
                    continue;
                }
                $out[] = ['type' => 'not_sent', 'church' => ['id' => $church->id, 'name' => $church->name],
                    'district' => $church->district ? ['id' => $church->district->id, 'name' => $church->district->name] : null,
                    'sabbath' => $sabbath, 'submission_id' => null, 'detail' => [], 'acknowledged_note' => null];
            }
        }

        return $out;
    }

    /** @return Collection<int, Collection<int, Attachment>> the files of the reports, by report id */
    private static function slipsOf(Collection $submissions): Collection
    {
        if ($submissions->isEmpty()) {
            return collect();
        }

        return Attachment::query()->whereIn('submission_id', $submissions->pluck('id')->all())
            ->get(['id', 'submission_id', 'field_key', 'banking_date', 'amount'])->groupBy('submission_id');
    }

    /** The decimal of a scalar field found by its key in any section, or null when the version has none. */
    private static function fieldValue(array $definition, array $answers, string $key): ?BigDecimal
    {
        if ($key === '') {
            return null;
        }
        foreach ($definition['sections'] ?? [] as $section) {
            if (in_array($section['layout'] ?? null, ['repeating_table', 'matrix', 'church_table', 'blocks'], true)) {
                continue;
            }
            foreach ([...($section['fields'] ?? []), ...($section['rows'] ?? [])] as $field) {
                if (is_array($field) && ($field['key'] ?? null) === $key) {
                    return BigDecimal::of(GiverRows::decimal($answers[$section['key']][$key] ?? null));
                }
            }
        }

        return null;
    }

    private static function shown(array $week): array
    {
        return array_filter($week, fn ($k) => ! str_starts_with((string) $k, '_'), ARRAY_FILTER_USE_KEY);
    }

    private static function exception(string $type, array $week, array $detail, ?string $note = null): array
    {
        return ['type' => $type, 'church' => $week['church'], 'district' => $week['district'], 'sabbath' => $week['sabbath'],
            'submission_id' => $week['submission_id'], 'detail' => $detail, 'acknowledged_note' => $note];
    }

    private static function conferenceOf(Collection $churches): ?int
    {
        $id = (int) ($churches->first()->conference_id ?? 0);

        return $id === 0 ? null : $id;
    }

    private static function currencyOf(Collection $churches): string
    {
        return TreasuryRollups::currency((int) ($churches->first()->conference_id ?? 0));
    }
}
