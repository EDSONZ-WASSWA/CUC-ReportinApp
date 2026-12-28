<?php

use App\Models\Church;
use App\Models\District;
use App\Models\Form;
use App\Models\Period;
use App\Models\Submission;
use App\Services\ReportingRules;
use App\Services\Structure\StructureTimeline;
use App\Support\CurrentConference;
use App\Support\Settings\Settings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 * L229: the officer Home answers within the 2 s server budget of every Home (L213.5) at each place
 * level (conference, zone, district, church) over the fiscal year. The seed gets a year of sent
 * statistics and tithe reports from every district, each with church rows for six churches and 20
 * rows of fields no Home shows. Timed as in Phase7HomeSpeedTest: the faster of two requests after a
 * first one per place, so the measure is the server's own work, not the test's bulk insert.
 */

const P8S_BUDGET_MS = 2000;

function p8sIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(DB::table('conferences')->where('slug', 'cuc')->value('id'), $fn);
}

/** A year of sent reports with district totals and church rows; returns one district and one of its churches. */
function p8sLoad(): array
{
    return p8sIn(function () {
        $conferenceId = (int) DB::table('conferences')->where('slug', 'cuc')->value('id');
        $forms = Form::query()->whereIn('key', ['secretary_stats_q', 'church_tithe_q'])->get()->keyBy('key');
        $fields = [
            'secretary_stats_q' => ['stats.6', 'stats.4a', 'stats.3c', 'stats.4b', 'stats.5a', 'stats.5b'],
            'church_tithe_q' => ['tithe.total_received', 'tithe.total_remitted', 'tithe.m1_received', 'tithe.m2_received',
                'tithe.m3_received', 'tithe.m1_remitted', 'tithe.m2_remitted', 'tithe.m3_remitted', 'tithe.quarterly_target'],
        ];
        $districts = District::query()->get(['id', 'zone_id']);
        $churches = [];
        foreach ($districts as $district) {
            foreach (range(1, 6) as $i) {
                $churches[$district->id][] = Church::query()->create(['district_id' => $district->id, 'name' => "P8S {$district->id} Church {$i}", 'type' => 'organised'])->id;
            }
        }
        $quarters = Period::query()->where('cycle', 'quarterly')->where('year', 2026)->orderBy('number')->get();
        $now = now()->toDateTimeString();
        $rows = [];
        foreach ($quarters as $quarter) {
            foreach ($forms as $key => $form) {
                foreach ($districts as $district) {
                    $s = Submission::query()->create([
                        'form_id' => $form->id, 'form_version_id' => $form->current_version_id, 'period_id' => $quarter->id,
                        'subject_type' => 'district', 'district_id' => $district->id, 'zone_id' => $district->zone_id,
                        'status' => 'submitted', 'is_late' => false, 'submitted_at' => now(),
                        'reference_no' => "P8S-{$key}-{$quarter->id}-{$district->id}",
                    ]);
                    $metric = fn (string $field, ?string $row, ?int $church, int $v) => [
                        'conference_id' => $conferenceId, 'submission_id' => $s->id, 'form_id' => $s->form_id, 'period_id' => $s->period_id,
                        'district_id' => $s->district_id, 'zone_id' => $s->zone_id, 'church_id' => $church, 'field_key' => $field, 'row_key' => $row,
                        'value_num' => (string) $v, 'created_at' => $now, 'updated_at' => $now,
                    ];
                    foreach ($fields[$key] as $field) {
                        $rows[] = $metric($field, '_totals', null, 600);
                        foreach ($churches[$district->id] as $churchId) {
                            $rows[] = $metric($field, 'church_'.$churchId, $churchId, 100);
                        }
                    }
                    foreach (range(1, 20) as $i) {
                        $rows[] = $metric('other.f'.$i, null, null, $i);
                    }
                }
            }
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table('metrics')->insert($chunk);
        }
        $district = District::query()->where('name', 'Makerere')->firstOrFail();

        return [$district, $churches[$district->id][0]];
    });
}

/** @return array{0: float, 1: string} [milliseconds, context.level] */
function p8sHome(TestCase $t, array $headers, string $query): array
{
    Auth::forgetGuards();
    Settings::instance()->forget();
    app()->forgetInstance(ReportingRules::class);
    StructureTimeline::forget();
    $start = hrtime(true);
    $level = $t->getJson('/api/v1/dashboard?'.$query, $headers)->assertOk()->json('context.level');

    return [(hrtime(true) - $start) / 1e6, $level];
}

test('the officer Home answers within its budget at every place level over the fiscal year (L229)', function () {
    /** @var TestCase $this */
    $president = $this->makeUser('president');
    $headers = $this->tokenHeaders($president);
    [$district, $churchId] = p8sLoad();
    $places = [
        'conference' => 'range=year',
        'zone' => "range=year&zone={$district->zone_id}",
        'district' => "range=year&district={$district->id}",
        'church' => "range=year&church={$churchId}",
    ];

    foreach ($places as $query) {
        p8sHome($this, $headers, $query);
    }
    foreach ($places as $level => $query) {
        [$a, $seen] = p8sHome($this, $headers, $query);
        [$b] = p8sHome($this, $headers, $query);
        $ms = min($a, $b);
        expect($seen)->toBe($level)
            ->and($ms)->toBeLessThan(P8S_BUDGET_MS, "{$level}: the officer Home took {$ms} ms of server time");
    }
});
