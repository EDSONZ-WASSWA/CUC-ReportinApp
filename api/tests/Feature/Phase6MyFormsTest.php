<?php

use App\Models\Form;
use App\Models\FormVersion;
use App\Models\Period;
use App\Models\PeriodWaiver;
use App\Models\Posting;
use App\Models\Submission;
use App\Models\User;
use App\Services\SendGate;
use App\Support\CurrentConference;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/*
 * Phase 6 My Forms (L173, L194): the current period and every earlier report not yet sent that
 * ended in the last 12 months (owed from the posting's start), so the report that may be sent once
 * a period ends is never hidden; department, days left in the conference timezone (D82), the send
 * gate and the quarter-end flag on every item.
 */

function p6mH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

function p6mIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function p6mQuarter(int $year, int $number): Period
{
    return Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('year', $year)->where('number', $number)->firstOrFail();
}

/** Date the form's published versions back, as if it had been live all year. */
function p6mLiveSince(string $key, string $at): Form
{
    return p6mIn(function () use ($key, $at) {
        $form = Form::query()->where('key', $key)->firstOrFail();
        FormVersion::query()->where('form_id', $form->id)->whereNotNull('published_at')->update(['published_at' => $at]);

        return $form;
    });
}

/** L194: a report with no draft is owed only from the posting's start; date the pastor's posting back. */
function p6mPostedSince(User $user, string $date): User
{
    p6mIn(fn () => Posting::query()->where('user_id', $user->id)->update(['starts_on' => $date]));

    return $user;
}

function p6mReport(Form $form, Period $period, int $districtId, string $status): Submission
{
    return p6mIn(fn () => Submission::query()->create([
        'form_id' => $form->id, 'form_version_id' => $form->current_version_id, 'period_id' => $period->id,
        'subject_type' => 'district', 'district_id' => $districtId, 'zone_id' => test()->district('Makerere')->zone_id,
        'status' => $status, 'answers' => [], 'submitted_at' => $status === 'submitted' ? now() : null,
        'reference_no' => $status === 'submitted' ? 'P6M-'.$period->id : null,
    ]));
}

/** Whole days from one date to another (both Y-m-d). */
function p6mDays(string $from, string $to): int
{
    return (int) Carbon::parse($from, 'UTC')->diffInDays(Carbon::parse($to, 'UTC'), false);
}

/** @return Collection<int, array<string, mixed>> the items of one form */
function p6mItems(User $user, string $key, string $query = ''): Collection
{
    return collect(test()->getJson('/api/v1/my/forms'.$query, p6mH($user))->assertOk()->json('data'))->where('form.key', $key)->values();
}

test('My Forms never hides the report that is due: the current period and every earlier unsent one', function () {
    $this->onDate(TestCase::BEFORE_2027); // 15 Nov 2026: Q4 is current, Q1 to Q3 are earlier
    $district = $this->district('Makerere');
    $pastor = p6mPostedSince($this->makeUser('district_pastor', $district), '2025-06-01');
    $form = p6mLiveSince('sabbath_school_q', '2025-12-01 08:00:00');
    [$q1, $q2, $q3, $q4] = [p6mQuarter(2026, 1), p6mQuarter(2026, 2), p6mQuarter(2026, 3), p6mQuarter(2026, 4)];
    $draft = p6mReport($form, $q3, $district->id, 'draft');   // started, not sent: stays
    p6mReport($form, $q2, $district->id, 'submitted');       // sent: drops out
    // Q1 has no report: overdue, stays.

    $items = p6mItems($pastor, 'sabbath_school_q');
    expect($items->pluck('period.id')->all())->toEqualCanonicalizing([$q4->id, $q3->id, $q1->id]);
    $byPeriod = $items->keyBy('period.id');
    expect($byPeriod[$q3->id]['submission_id'])->toBe($draft->id)
        ->and($byPeriod[$q3->id]['display_status'])->toBe('overdue')
        ->and($byPeriod[$q3->id]['days_left'])->toBe(p6mDays('2026-11-15', $byPeriod[$q3->id]['period']['due_on']))
        ->and($byPeriod[$q3->id]['days_left'])->toBeLessThan(0)
        ->and($byPeriod[$q1->id]['display_status'])->toBe('not_started')
        ->and($byPeriod[$q4->id]['days_left'])->toBe(p6mDays('2026-11-15', $byPeriod[$q4->id]['period']['due_on']))
        ->and($byPeriod[$q4->id]['days_left'])->toBeGreaterThan(0)
        ->and($byPeriod[$q4->id]['quarter_end'])->toBeTrue()
        ->and($byPeriod[$q4->id]['period']['ends_on'])->toBe('2026-12-31')
        ->and($byPeriod[$q4->id]['period']['cycle'])->toBe('quarterly')
        ->and($byPeriod[$q4->id]['department']['key'])->toBe('personal_ministry_amr_men')
        // 2026 rule "monthlies first", and the monthly grid went live after these quarters began.
        ->and($byPeriod[$q3->id]['send_open'])->toBeTrue()
        ->and($byPeriod[$q3->id]['send_opens_on'])->toBeNull();

    // Every status with include_past: the current period and the 4 before it (here the whole year).
    expect(p6mItems($pastor, 'sabbath_school_q', '?include_past=1')->pluck('period.id')->all())
        ->toEqualCanonicalizing([$q4->id, $q3->id, $q2->id, $q1->id]);

    // A waived quarter is not owed (D64).
    p6mIn(fn () => PeriodWaiver::query()->create([
        'form_id' => $form->id, 'period_id' => $q1->id, 'subject_type' => 'district', 'district_id' => $district->id,
        'reason' => 'Pastor on leave', 'granted_by' => $pastor->id, 'granted_at' => now(),
    ]));
    expect(p6mItems($pastor, 'sabbath_school_q')->pluck('period.id')->all())->toEqualCanonicalizing([$q4->id, $q3->id]);

    // L201: youth_q's seeded version has no applies_from, so it has always applied: every unsent
    // quarter since the posting started is owed.
    expect(p6mItems($pastor, 'youth_q')->pluck('period.id')->all())->toBe([$q4->id, $q3->id, $q2->id, $q1->id]);
    // A version that applies from a date owes nothing that ended before it.
    p6mIn(fn () => FormVersion::query()->where('form_id', Form::query()->where('key', 'youth_q')->value('id'))
        ->whereNotNull('published_at')->update(['applies_from' => '2026-10-01']));
    expect(p6mItems($pastor, 'youth_q')->pluck('period.id')->all())->toBe([$q4->id]);
    // Officers' forms carry no department (the app shows them under "Officers").
    expect(p6mItems($pastor, 'secretary_stats_q')->first()['department'])->toBeNull()
        ->and(p6mItems($pastor, 'secretary_stats_q')->first()['form']['goes_to'])->not->toBe('');
});

test('days left are counted in the conference timezone (D82)', function () {
    // 00:30 on 6 October in Kampala is still 5 October in UTC: the Q3 report is one day overdue.
    $this->onDate('2026-10-06 00:30:00');
    $district = $this->district('Makerere');
    $pastor = $this->makeUser('district_pastor', $district);
    $form = p6mLiveSince('sabbath_school_q', '2025-12-01 08:00:00');
    p6mReport($form, p6mQuarter(2026, 3), $district->id, 'draft');

    $q3 = p6mItems($pastor, 'sabbath_school_q')->firstWhere('period.id', p6mQuarter(2026, 3)->id);
    // Counted from 6 October (Kampala), not 5 October (UTC); CUC's reports are due 5 days after the end.
    expect($q3['days_left'])->toBe(p6mDays('2026-10-06', $q3['period']['due_on']))
        ->and($q3['period']['due_on'])->toBe('2026-10-05')
        ->and($q3['days_left'])->toBe(-1)
        ->and($q3['display_status'])->toBe('overdue');
});

test('the send gate and the quarter-end flag on My Forms follow the reporting policy', function () {
    $this->onDate('2027-02-10 09:00:00'); // Q1 2027 waits for its end; Q4 2026 waits for its monthlies
    $district = $this->district('Makerere');
    $pastor = p6mPostedSince($this->makeUser('district_pastor', $district), '2025-06-01');
    $form = p6mLiveSince('sabbath_school_q', '2025-12-01 08:00:00');
    p6mLiveSince('church_monthly', '2025-12-01 08:00:00');
    $q4 = p6mQuarter(2026, 4);
    $q1 = p6mQuarter(2027, 1);

    $items = p6mItems($pastor, 'sabbath_school_q')->keyBy('period.id');
    expect($items[$q1->id]['send_open'])->toBeFalse()
        ->and($items[$q1->id]['send_opens_on'])->toBe('2027-04-01')
        // October to December 2026 of the President's report are missing: no date opens it.
        ->and($items[$q4->id]['send_open'])->toBeFalse()
        ->and($items[$q4->id]['send_opens_on'])->toBeNull();

    // The same answer as the send gate itself on a real draft.
    $draft = p6mReport($form, $q4, $district->id, 'draft');
    expect(p6mIn(fn () => SendGate::state($draft->fresh()->load('form', 'period'))['open']))->toBeFalse();

    // Monthly periods: only the one ending a quarter carries the flag (December 2026, not January 2027).
    $monthly = p6mItems($pastor, 'youth_m', '?include_past=1')->keyBy('period.label');
    expect($monthly['December 2026']['quarter_end'])->toBeTrue()
        ->and($monthly['January 2027']['quarter_end'])->toBeFalse()
        ->and($monthly['January 2027']['send_open'])->toBeTrue();
});

test('the profile counts as due exactly the unsent reports of the My Forms list', function () {
    $this->onDate(TestCase::BEFORE_2027);
    $district = $this->district('Makerere');
    $pastor = p6mPostedSince($this->makeUser('district_pastor', $district), '2025-06-01');
    $form = p6mLiveSince('sabbath_school_q', '2025-12-01 08:00:00');
    p6mReport($form, p6mQuarter(2026, 4), $district->id, 'submitted');

    $list = collect($this->getJson('/api/v1/my/forms', p6mH($pastor))->assertOk()->json('data'));
    $due = collect($this->getJson('/api/v1/me/summary', p6mH($pastor))->assertOk()->json('tiles'))->firstWhere('key', 'reports_due')['value'];
    expect($due)->toBe($list->whereNotIn('display_status', ['submitted', 'late'])->count())
        // Q1 to Q3 of the Sabbath School report are earlier and unsent: owed.
        ->and($list->where('form.key', 'sabbath_school_q')->whereNotIn('display_status', ['submitted', 'late'])->count())->toBe(3);
});
