<?php

use App\Models\Church;
use App\Models\Form;
use App\Models\Giver;
use App\Models\Period;
use App\Models\Posting;
use App\Models\Submission;
use App\Models\User;
use App\Services\Structure\StructureTimeline;
use App\Services\SubmissionService;
use App\Support\Access;
use App\Support\CurrentConference;
use App\Support\Settings\Settings;
use Database\Seeders\ProposedFormsSeeder;
use Illuminate\Support\Facades\Auth;

/*
 * Phase 11, the Lead's decisions L322: "Total No. of Participants" counts the named givers once
 * each, and a treasury report of an audited period says so on its list row and its payload.
 */

function p322H(User $user): array
{
    Auth::forgetGuards();
    Settings::instance()->forget();

    return test()->tokenHeaders($user);
}

function p322In(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

/** A church in Makerere with its treasurer and the published proposal. */
function p322Setup(string $name): array
{
    $district = test()->district('Makerere');
    $church = p322In(fn () => Church::query()->create(['district_id' => $district->id, 'name' => $name, 'type' => 'organised']));
    StructureTimeline::forget();
    $treasurer = test()->makeUser(Access::CHURCH_TREASURER);
    p322In(fn () => Posting::query()->create([
        'user_id' => $treasurer->id, 'post_type' => Posting::TYPE_CHURCH, 'position' => Posting::CHURCH_TREASURER,
        'district_id' => $district->id, 'church_id' => $church->id, 'status' => 'active', 'starts_on' => '2026-01-01',
    ]));
    p322In(fn () => (new ProposedFormsSeeder)->run());
    $form = p322In(fn () => Form::query()->where('key', 'church_weekly')->firstOrFail());

    return [$church, $treasurer, $form];
}

function p322Sabbath(string $date): Period
{
    return Period::withoutGlobalScope('conference')->where('cycle', 'weekly')->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->firstOrFail();
}

function p322Giver(Church $church, User $treasurer, string $name, string $gender): Giver
{
    return p322In(fn () => Giver::query()->create([
        'conference_id' => $church->conference_id, 'church_id' => $church->id, 'name' => $name, 'name_normalised' => Giver::normalise($name),
        'gender' => $gender, 'notice_version' => 1, 'informed_at' => now(), 'added_by' => $treasurer->id,
    ]));
}

test('participants counts the named givers once each: 5 givers, one of them twice, and 2 loose rows are 5, saved and saved again (L322.1)', function () {
    [$church, $treasurer, $form] = p322Setup('Participants Church');
    $givers = collect([['Nakato Sarah', 'F'], ['Okello John', 'M'], ['Achan Grace', 'F'], ['Mukasa Paul', 'M'], ['Namubiru Ruth', 'F']])
        ->map(fn ($g) => p322Giver($church, $treasurer, $g[0], $g[1]));
    $rows = $givers->map(fn (Giver $g, int $i) => ['giver' => ['giver_id' => $g->id], 'receipt_no' => $i + 1, 'fund_tithe' => 1000])->all();
    $rows[] = ['giver' => ['giver_id' => $givers[0]->id], 'receipt_no' => 6, 'fund_tithe' => 500];
    $rows[] = ['giver' => ['loose' => true], 'receipt_no' => 7, 'fund_tithe' => 300];
    $rows[] = ['giver' => ['loose' => true], 'receipt_no' => 8, 'fund_tithe' => 200];

    $draft = p322In(function () use ($treasurer, $form, $rows) {
        $draft = SubmissionService::draft($treasurer, $form, p322Sabbath('2026-11-14'));
        SubmissionService::saveDraft($draft, ['cash_book' => $rows, 'statement' => ['brought_forward' => 0, 'less_payment' => 0]], [], $treasurer);

        return $draft->refresh();
    });
    expect($draft->answers['participants']['participants'])->toBe(5);

    // The app sends the stored answers back, with the cash book's _totals row: the stored table is keyed.
    expect($draft->answers['cash_book'])->toHaveKey('_totals');
    p322In(fn () => SubmissionService::saveDraft($draft, $draft->answers, [], $treasurer));
    expect($draft->refresh()->answers['participants']['participants'])->toBe(5)
        ->and($this->getJson("/api/v1/submissions/{$draft->id}", p322H($treasurer))->assertOk()->json('submission.answers.participants.participants'))->toBe(5);
});

test('a report of an audited period says closed on its payload and its list row; another week says null (L322.2)', function () {
    [$church, $treasurer, $form] = p322Setup('Closed Rows Church');
    $et = $this->makeUser('executive_treasurer');
    $auditor = $this->makeUser(Access::CHURCH_AUDITOR);
    $this->postJson('/api/v1/auditor-assignments', ['user_id' => $auditor->id, 'church_id' => $church->id, 'starts_on' => '2026-10-01'], p322H($et))->assertCreated();
    [$october, $november] = p322In(fn () => [
        SubmissionService::draft($treasurer, $form, p322Sabbath('2026-10-31')),
        SubmissionService::draft($treasurer, $form, p322Sabbath('2026-11-07')),
    ]);
    $closed = fn (Submission $s) => $this->getJson("/api/v1/submissions/{$s->id}", p322H($treasurer))->assertOk()->json('submission.closed');
    expect($closed($october))->toBeNull();

    $month = Period::withoutGlobalScope('conference')->where('cycle', 'monthly')->where('starts_on', '2026-10-01')->firstOrFail();
    $this->postJson('/api/v1/audit/periods', ['church_id' => $church->id, 'period_id' => $month->id], p322H($auditor))->assertCreated();

    expect($closed($october))->toBe('period_audited')->and($closed($november))->toBeNull();
    $rows = collect($this->getJson('/api/v1/submissions?form=church_weekly', p322H($treasurer))->assertOk()->json('data'))->keyBy('id');
    expect($rows)->toHaveKeys([$october->id, $november->id])
        ->and($rows[$october->id]['closed'])->toBe('period_audited')
        ->and($rows[$november->id]['closed'])->toBeNull();
});
