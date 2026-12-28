<?php

use App\Models\Church;
use App\Models\Conference;
use App\Models\District;
use App\Models\Form;
use App\Models\FormVersion;
use App\Models\Period;
use App\Models\Posting;
use App\Models\Submission;
use App\Models\SubmissionSignoff;
use App\Models\User;
use App\Models\Zone;
use App\Services\RecipientResolver;
use App\Services\Structure\StructureTimeline;
use App\Services\SubmissionService;
use App\Support\CurrentConference;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/*
 * The demo dataset backdates each send into its period's filing window. Everything the send wrote
 * moves with it, so the demo shows one date per send: the sent times, the history row, the
 * treasurer's confirmation, the notifications and the metrics. Audit rows are never changed.
 */

function ddIn(callable $fn): mixed
{
    $registrar = app(PermissionRegistrar::class);
    $previous = $registrar->getPermissionsTeamId();
    $id = test()->cuc()->id;
    $registrar->setPermissionsTeamId($id);
    try {
        return app(CurrentConference::class)->within($id, $fn);
    } finally {
        $registrar->setPermissionsTeamId($previous);
    }
}

it('backdates the send history row, the confirmation and the notifications with submitted_at', function () {
    $district = $this->district('Makerere');
    ddIn(function () use ($district) {
        foreach (['DD Church One', 'DD Church Two'] as $name) {
            Church::query()->create(['district_id' => $district->id, 'name' => $name, 'type' => 'organised']);
        }
    });
    $pastor = $this->makeUser('district_pastor', $district);
    $form = ddIn(fn () => Form::query()->where('key', 'monthly_financial')->firstOrFail());
    // A member of the form's receiving unit, so the send writes a "report submitted" notification.
    $unitId = ddIn(fn () => RecipientResolver::recipientUnitIds($form)->first());
    expect($unitId)->not->toBeNull();
    $receiver = $this->makeUser('departmental_director');
    ddIn(fn () => Posting::query()->create([
        'user_id' => $receiver->id, 'post_type' => Posting::TYPE_UNIT, 'position' => 'director',
        'department_id' => $unitId, 'status' => 'active', 'starts_on' => now()->subDay()->toDateString(),
    ]));
    $period = ddIn(fn () => Period::query()->where('cycle', 'monthly')->orderByDesc('year')->orderByDesc('number')
        ->get()->first(fn (Period $p) => $p->starts_on->isPast()));

    $seeder = new DemoDataSeeder;
    $notificationsBefore = (int) DB::table('app_notifications')->max('id');
    $sent = ddIn(function () use ($seeder, $pastor, $form, $period) {
        $draft = SubmissionService::draft($pastor, $form, $period);
        $answers = (fn (Submission $s) => $this->generateAnswers($s))->call($seeder, $draft);
        $saved = SubmissionService::saveDraft($draft, $answers, [], $pastor);
        $warnings = array_column(array_filter(SubmissionService::preview($saved)['violations'] ?? [],
            fn ($v) => $v['severity'] === 'warning'), 'id');

        return SubmissionService::submit($saved, $pastor, $warnings);
    });
    expect($sent->status)->toBe('submitted');
    $windowHours = $sent->edit_window_ends_at ? $sent->submitted_at->diffInSeconds($sent->edit_window_ends_at) : null;
    // The treasurer side of a treasury send (D3): the seeder's authors are pastors, so stand one in.
    ddIn(fn () => SubmissionSignoff::query()->create([
        'conference_id' => $sent->conference_id, 'submission_id' => $sent->id,
        'side' => 'treasurer', 'user_id' => $pastor->id, 'signed_at' => now(),
    ]));
    $auditBefore = DB::table('audit_logs')->where('subject_type', 'submission')->where('subject_id', $sent->id)
        ->orderBy('id')->pluck('created_at')->all();

    $at = Carbon::parse($period->due_on ?? now())->subDays(3)->setTime(9, 30);
    $after = ddIn(fn () => (fn () => $this->backdateSend($sent, $at, false, $notificationsBefore))->call($seeder));

    $at = $at->toDateTimeString();
    expect($after->submitted_at->toDateTimeString())->toBe($at)
        ->and($after->first_submitted_at->toDateTimeString())->toBe($at)
        ->and($after->is_late)->toBeFalse()
        ->and($after->created_at->lte($after->submitted_at))->toBeTrue();
    if ($windowHours !== null) {
        expect($after->submitted_at->diffInSeconds($after->edit_window_ends_at))->toBe($windowHours);
    }

    $revision = DB::table('submission_revisions')->where('submission_id', $sent->id)->where('action', 'submit')->first();
    expect(Carbon::parse($revision->created_at)->toDateTimeString())->toBe($at);

    $signoff = DB::table('submission_signoffs')->where('submission_id', $sent->id)->first();
    expect(Carbon::parse($signoff->signed_at)->toDateTimeString())->toBe($at);

    $notifications = DB::table('app_notifications')->where('id', '>', $notificationsBefore)
        ->where('type', 'report_submitted')->where('data->submission_id', $sent->id)->pluck('created_at');
    expect($notifications)->not->toBeEmpty();
    foreach ($notifications as $created) {
        expect(Carbon::parse($created)->toDateTimeString())->toBe($at);
    }

    foreach (DB::table('metrics')->where('submission_id', $sent->id)->pluck('created_at') as $created) {
        expect(Carbon::parse($created)->toDateTimeString())->toBe($at);
    }

    // Audit rows keep the time the seeder ran.
    expect(DB::table('audit_logs')->where('subject_type', 'submission')->where('subject_id', $sent->id)
        ->orderBy('id')->pluck('created_at')->all())->toBe($auditBefore);

    // The history the app shows has the one date.
    $res = $this->getJson("/api/v1/submissions/{$sent->id}/revisions", $this->tokenHeaders($pastor))->assertOk();
    expect($res->json('data.0.created_at'))->toBe($after->submitted_at->toIso8601String());
});

it('seeds the showcase district with its pastor, associate and approved church treasurers, and a zone leader with both roles (L194)', function () {
    $kireka = $this->district(DemoDataSeeder::SHOWCASE_DISTRICT);
    ddIn(function () use ($kireka) {
        foreach (['DD Kireka Alpha', 'DD Kireka Beta'] as $name) {
            Church::query()->create(['district_id' => $kireka->id, 'name' => $name, 'type' => 'organised']);
        }
        StructureTimeline::forget();
        $seeder = new DemoDataSeeder;
        (fn () => $this->seedPeople(Conference::query()->findOrFail(test()->cuc()->id)))->call($seeder);
    });
    $user = fn (string $email) => User::query()->where('email', $email)->firstOrFail();
    $postings = fn (User $u) => Posting::withoutGlobalScope('conference')->where('user_id', $u->id)->where('status', 'active')->get();
    $roles = fn (User $u) => ddIn(fn () => User::query()->findOrFail($u->id)->getRoleNames()->sort()->values()->all());

    $pastor = $user('pastor@cuc.org');
    expect($postings($pastor)->where('district_id', $kireka->id)->where('position', 'district_pastor'))->toHaveCount(1)
        ->and($postings($user('associate@cuc.org'))->where('district_id', $kireka->id)->where('position', 'associate_pastor'))->toHaveCount(1);

    // The zone leader pastors the first other district of the zone and holds both roles.
    $zone = Zone::withoutGlobalScope('conference')->findOrFail($kireka->zone_id);
    $leader = $postings(User::query()->whereIn('id', Posting::withoutGlobalScope('conference')->where('post_type', 'zone')
        ->where('zone_id', $zone->id)->select('user_id'))->firstOrFail());
    $home = District::withoutGlobalScope('conference')->where('zone_id', $zone->id)->where('name', '!=', DemoDataSeeder::SHOWCASE_DISTRICT)->orderBy('id')->firstOrFail();
    $leaderUser = User::query()->findOrFail($leader->first()->user_id);
    expect($leader->where('district_id', $home->id)->where('position', 'district_pastor'))->toHaveCount(1)
        ->and($roles($leaderUser))->toBe(['district_pastor', 'zone_leader']);

    // One approved treasurer per church, approved by the pastor; the first is church.treasurer@cuc.org.
    $churchIds = Church::withoutGlobalScope('conference')->where('district_id', $kireka->id)->pluck('id')->all();
    $treasurers = Posting::withoutGlobalScope('conference')->where('post_type', 'church')->where('position', 'church_treasurer')
        ->whereIn('church_id', $churchIds)->where('status', 'active')->get();
    expect($treasurers->pluck('church_id')->sort()->values()->all())->toBe(collect($churchIds)->sort()->values()->all());
    $first = $user('church.treasurer@cuc.org');
    expect($first->status)->toBe('approved')
        ->and((int) $first->decided_by)->toBe($pastor->id)
        ->and($treasurers->pluck('user_id'))->toContain($first->id)
        ->and($roles($first))->toBe(['church_treasurer']);
});

it('chains the demo figures from the report before, sent or not, and keeps tithe targets near the tithe (L194)', function () {
    $district = $this->district('Makerere');
    ddIn(fn () => FormVersion::query()->whereNotNull('published_at')->update(['published_at' => '2025-12-01 08:00:00']));
    $church = ddIn(fn () => Church::query()->create(['district_id' => $district->id, 'name' => 'DD Chain Church', 'type' => 'organised']));
    $pastor = $this->makeUser('district_pastor', $district);
    $quarter = fn (int $n) => Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('year', 2026)->where('number', $n)->firstOrFail();
    $seeder = new DemoDataSeeder;
    $row = 'church_'.$church->id;

    // Q3 is a draft that closes at 110; Q4's opening membership is that figure, though Q3 was never sent.
    $q4Answers = ddIn(function () use ($pastor, $quarter, $seeder, $row, $church) {
        $stats = Form::query()->where('key', 'secretary_stats_q')->firstOrFail();
        $q3 = SubmissionService::draft($pastor, $stats, $quarter(3));
        SubmissionService::saveDraft($q3, ['stats' => [$row => ['_church_id' => $church->id, '3a' => 0, '3b' => 0, '3c' => 100,
            '4a' => 10, '4b' => 0, '4c' => 0, '4d' => 0, '5a' => 0, '5b' => 0, '5c' => 0, '5d' => 0, '5e' => 0, '16a' => 0, '16b' => 0]]], null, $pastor);
        expect((int) $q3->fresh()->answers['stats'][$row]['6'])->toBe(110);
        $q4 = SubmissionService::draft($pastor, $stats, $quarter(4))->load('period');

        return (fn (Submission $s) => $this->generateAnswers($s))->call($seeder, $q4);
    });
    expect($q4Answers['stats'][$row]['3c'])->toEqual(110);

    // Each church's quarterly target is its quarter's tithe received, give or take 15 per cent (to 10,000).
    $tithe = ddIn(function () use ($pastor, $quarter, $seeder) {
        $form = Form::query()->where('key', 'church_tithe_q')->firstOrFail();
        $draft = SubmissionService::draft($pastor, $form, $quarter(4))->load('period');

        return (fn (Submission $s) => $this->generateAnswers($s))->call($seeder, $draft)['tithe'];
    });
    expect($tithe)->toHaveKey($row);
    foreach ($tithe as $key => $cells) {
        $received = (int) $cells['m1_received'] + (int) $cells['m2_received'] + (int) $cells['m3_received'];
        expect($cells['quarterly_target'])->toBeGreaterThanOrEqual((int) (round($received * 0.85 / 10000) * 10000))
            ->and($cells['quarterly_target'])->toBeLessThanOrEqual((int) (round($received * 1.15 / 10000) * 10000));
    }
});
