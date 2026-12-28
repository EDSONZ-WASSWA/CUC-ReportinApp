<?php

use App\Models\District;
use App\Models\Form;
use App\Models\Period;
use App\Models\Submission;
use App\Models\User;
use App\Services\ReportingRules;
use App\Services\Structure\StructureTimeline;
use App\Support\CurrentConference;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 * L213.5: the Home must be fast. Every view's GET /dashboard is timed on the test seed with a year of
 * sent reports from every district, each with 20 metric rows of fields no Home shows beside its
 * figures, and must answer within the budget.
 *
 * What is timed is the server's own work: the faster of two requests in a row, after one request per
 * view. The first request loads the classes and merges the index changes the bulk insert left
 * buffered, a cost of the test's insert; the faster of two keeps the disk out, so the measure does not
 * depend on the buffer pool of the machine (on the development machine, 16 MB that MariaDB empties
 * within a second, every page then read from a hard disk at about 10 ms, L213.5).
 */

// Server time of one GET /dashboard in the test process (routing, middleware, the answer and its
// JSON), per view. Measured on the development machine at 0.2 s to 0.5 s (department 472 ms,
// officer 360, zone 198, pastor 224); 2 s is four times the slowest and still fails a Home of
// several seconds, such as the 4 to 9 s the real-API check timed.
const P7S_BUDGET_MS = 2000;

function p7sHelper(TestCase $t, string $method, mixed ...$args): mixed
{
    return (fn () => $this->{$method}(...$args))->call($t);
}

function p7sIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(DB::table('conferences')->where('slug', 'cuc')->value('id'), $fn);
}

/** The four started quarters up to the current one, oldest first. */
function p7sQuarters(): Collection
{
    return Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')
        ->where('starts_on', '<=', now()->toDateString())
        ->orderByDesc('starts_on')->limit(4)->get()->reverse()->values();
}

/**
 * A sent secretary statistics and youth quarterly report from every district for each of the four
 * quarters, with the figures the Homes show (membership, baptisms, gains and losses; the youth Home
 * statistics) and $others more rows of other fields.
 */
function p7sLoad(int $others): void
{
    p7sIn(function () use ($others) {
        $conferenceId = (int) DB::table('conferences')->where('slug', 'cuc')->value('id');
        $forms = Form::query()->whereIn('key', ['secretary_stats_q', 'youth_q'])->get()->keyBy('key');
        $figures = [
            'secretary_stats_q' => [['stats.6', '_totals'], ['stats.4a', '_totals'], ['stats.3c', '_totals'], ['stats.4b', '_totals'],
                ['stats.5a', '_totals'], ['stats.5b', '_totals']],
            'youth_q' => [['a_membership.total', '_totals'], ['a.a1', null], ['a.a2', null], ['b.b3', null], ['c.c2', null],
                ['a_persons.invested', '_totals'], ['a_persons.inducted', '_totals'],
                ['a_persons.invested', 'adventurers'], ['a_membership.total', 'adventurer']],
        ];
        $districts = District::query()->get(['id', 'zone_id']);
        $now = now()->toDateTimeString();
        $rows = [];
        foreach (p7sQuarters() as $quarter) {
            foreach ($forms as $key => $form) {
                foreach ($districts as $district) {
                    $s = Submission::query()->create([
                        'form_id' => $form->id, 'form_version_id' => $form->current_version_id, 'period_id' => $quarter->id,
                        'subject_type' => 'district', 'district_id' => $district->id, 'zone_id' => $district->zone_id,
                        'status' => 'submitted', 'is_late' => false, 'submitted_at' => now(),
                        'reference_no' => "P7S-{$key}-{$quarter->id}-{$district->id}",
                    ]);
                    $fields = $figures[$key];
                    foreach (range(1, $others) as $i) {
                        $fields[] = ['other.f'.$i, null];
                    }
                    foreach ($fields as [$field, $row]) {
                        $rows[] = [
                            'conference_id' => $conferenceId, 'submission_id' => $s->id, 'form_id' => $s->form_id, 'period_id' => $s->period_id,
                            'district_id' => $s->district_id, 'zone_id' => $s->zone_id, 'field_key' => $field, 'row_key' => $row,
                            'value_num' => (string) (($s->id * 7 + strlen($field)) % 90 + 5), 'created_at' => $now, 'updated_at' => $now,
                        ];
                    }
                }
            }
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table('metrics')->insert($chunk);
        }
    });
}

/** The four views: department (a director), officer (the president), zone (its leader) and pastor. */
function p7sUsers(TestCase $t): array
{
    $district = p7sHelper($t, 'district', 'Makerere');
    $director = p7sHelper($t, 'makeUser', 'departmental_director');
    $t->postToUnit($director, 'youth_chaplaincy_music');
    $zoneLeader = p7sHelper($t, 'makeUser', 'zone_leader');
    $t->postToZone($zoneLeader, $district->zone_id);

    return [
        'department' => $director,
        'conference' => p7sHelper($t, 'makeUser', 'president'),
        'zone' => $zoneLeader,
        'district' => p7sHelper($t, 'makeUser', 'district_pastor', $district),
    ];
}

/**
 * One GET /dashboard as a fresh request would run it: [milliseconds, role_view].
 *
 * @return array{0: float, 1: string}
 */
function p7sHome(TestCase $t, User $user, array $headers): array
{
    Auth::forgetGuards();
    app()->forgetInstance(ReportingRules::class);
    app()->forgetInstance(StructureTimeline::class);
    $start = hrtime(true);
    $view = $t->getJson('/api/v1/dashboard', $headers)->assertOk()->json('role_view');

    return [(hrtime(true) - $start) / 1e6, $view];
}

test('every Home answers within its server-time budget (L213.5)', function () {
    $users = p7sUsers($this);
    $headers = collect($users)->map(fn (User $u) => p7sHelper($this, 'tokenHeaders', $u));
    p7sLoad(20);

    collect($users)->each(fn (User $u, string $view) => p7sHome($this, $u, $headers[$view]));
    $times = collect($users)->map(function (User $u, string $view) use ($headers) {
        [$a, $role] = p7sHome($this, $u, $headers[$view]);
        [$b] = p7sHome($this, $u, $headers[$view]);

        return [min($a, $b), $role];
    });

    foreach ($times as $view => [$ms, $role]) {
        expect($role)->toBe($view)
            ->and($ms)->toBeLessThan(P7S_BUDGET_MS, "{$view}: the Home took {$ms} ms of server time");
    }
});
