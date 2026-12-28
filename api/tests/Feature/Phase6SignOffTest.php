<?php

use App\Models\AppNotification;
use App\Models\Church;
use App\Models\Form;
use App\Models\FormVersion;
use App\Models\Period;
use App\Models\Posting;
use App\Models\Submission;
use App\Models\User;
use App\Services\SubmissionEditService;
use App\Services\SubmissionService;
use App\Support\CurrentConference;
use Illuminate\Support\Facades\Auth;

/*
 * L175 (D3, D24): a church's treasury report waits for its district's pastor or an associate. When
 * it is sent, sent again after a return, or edited after it was sent, they are told (not the
 * sender), and it stays on their list until one of them confirms it. No CUC treasury form is seeded
 * yet, so the Sabbath School report stands in as a church treasury report needing confirmation.
 */

function p6oH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

function p6oIn(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

function p6oTreasuryForm(): Form
{
    return p6oIn(function () {
        $form = Form::query()->where('key', 'sabbath_school_q')->firstOrFail();
        $form->forceFill(['subject_level' => 'church', 'filler' => 'treasury', 'requires_sign_off' => true])->save();
        FormVersion::query()->where('form_id', $form->id)->update(['subject_level' => 'church']);

        return $form->fresh();
    });
}

/** Every required answer of the Sabbath School report. */
function p6oAnswers(): array
{
    $answers = [
        'head' => ['coordinator_name' => 'Jane Nansubuga', 'coordinator_contact' => '0772000111'],
        'a' => ['a1' => 2, 'a2' => 1, 'a3' => 5, 'a5' => 3, 'a6' => 4, 'a7' => 5],
        'j' => ['j1' => 8, 'j2' => 5, 'j3' => 10, 'j4' => 6],
        'h' => ['h1' => 0, 'h2' => 0, 'h3' => 0, 'h4' => 0],
        'l' => ['l_declaration' => true, 'l_leader_name' => 'Test Treasurer'],
    ];
    foreach (['b' => 9, 'c' => 9, 'd' => 7, 'e' => 8, 'f' => 6, 'g' => 7, 'i' => 6] as $section => $count) {
        for ($n = 1; $n <= $count; $n++) {
            $answers[$section]["{$section}{$n}"] = 0;
        }
    }

    return $answers;
}

/** The treasurer fills and sends the church's report through the service, as the app does. */
function p6oSend(User $treasurer, Form $form, Period $period): Submission
{
    return p6oIn(function () use ($treasurer, $form, $period) {
        $draft = SubmissionService::draft($treasurer, $form, $period);
        SubmissionService::saveDraft($draft, p6oAnswers(), [], $treasurer);

        return SubmissionService::submit($draft->refresh(), $treasurer);
    });
}

/** How many "waiting for your confirmation" notices the user has. */
function p6oTold(User $user): int
{
    return AppNotification::withoutGlobalScope('conference')->where('type', 'sign_off_waiting')->where('user_id', $user->id)->count();
}

test('a sent treasury report waits for the district pastors until one of them confirms it (L175)', function () {
    $district = $this->district('Makerere');
    $pastor = $this->makeUser('district_pastor', $district);
    $associate = $this->makeUser('district_pastor', $district, Posting::ASSOCIATE_PASTOR);
    $otherPastor = $this->makeUser('district_pastor', $this->district('Masaka'));
    $officer = $this->makeUser('executive_secretary');
    $church = p6oIn(fn () => Church::query()->create(['district_id' => $district->id, 'name' => 'Sign-off Church', 'type' => 'organised']));
    $treasurer = $this->makeUser('church_treasurer');
    p6oIn(fn () => Posting::query()->create([
        'user_id' => $treasurer->id, 'post_type' => Posting::TYPE_CHURCH, 'position' => Posting::CHURCH_TREASURER,
        'district_id' => $district->id, 'church_id' => $church->id, 'status' => 'active', 'starts_on' => now()->subDay()->toDateString(),
    ]));
    $form = p6oTreasuryForm();
    $q4 = Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('year', 2026)->where('number', 4)->firstOrFail();

    $sent = p6oSend($treasurer, $form, $q4);
    expect($sent->status)->toBe('submitted')->and($sent->subject_type)->toBe('church')->and($sent->church_id)->toBe($church->id);

    // Told: the district's pastor and associate; not the treasurer who sent it, nor another district.
    expect(AppNotification::withoutGlobalScope('conference')->where('type', 'sign_off_waiting')->pluck('user_id')->sort()->values()->all())
        ->toBe(collect([$pastor->id, $associate->id])->sort()->values()->all());
    $note = AppNotification::withoutGlobalScope('conference')->where('type', 'sign_off_waiting')->where('user_id', $pastor->id)->firstOrFail();
    expect($note->data)->toBe(['submission_id' => $sent->id])
        // L214.3: the text names the form by its display name, else its title.
        ->and($note->title)->toBe($form->displayName().' waiting for your confirmation')
        ->and($note->body)->toContain($treasurer->name)->toContain((string) $sent->reference_no)->toContain('Sign-off Church');

    // The list: the district's pastors only; a treasurer has nothing to confirm, an officer no list.
    $pending = fn (User $user) => collect($this->getJson('/api/v1/sign-offs/pending', p6oH($user))->assertOk()->json('data'));
    expect($pending($pastor)->pluck('id')->all())->toBe([$sent->id])
        ->and($pending($associate)->pluck('id')->all())->toBe([$sent->id])
        ->and($pending($otherPastor)->all())->toBe([])
        ->and($pending($treasurer)->all())->toBe([]);
    $this->getJson('/api/v1/sign-offs/pending', p6oH($officer))->assertForbidden();
    $row = $pending($pastor)->first();
    expect($row['sign_off']['treasurer']['by'])->toBe($treasurer->name)
        ->and($row['sign_off']['pastor'])->toBeNull()
        ->and($row['sign_off']['finalised_at'])->toBeNull()
        ->and($row['church'])->toBe('Sign-off Church')
        ->and($row['sent']['by']['id'])->toBe($treasurer->id)
        ->and($row)->toHaveKeys(['form', 'period', 'can', 'edit_request', 'filled_by']);

    // Confirmed by the associate: off both lists.
    $this->postJson("/api/v1/submissions/{$sent->id}/sign-off", [], p6oH($associate))->assertOk();
    expect($pending($pastor)->all())->toBe([])->and($pending($associate)->all())->toBe([]);

    // Edited after it was sent: the confirmation is cleared, it is back and they are told again.
    p6oIn(fn () => SubmissionEditService::edit($sent->fresh(), $treasurer, ['a' => ['a1' => 3]], ['a.a1']));
    expect($pending($pastor)->pluck('id')->all())->toBe([$sent->id])
        ->and(p6oTold($pastor))->toBe(2)
        ->and(p6oTold($associate))->toBe(2)
        ->and(p6oTold($treasurer))->toBe(0);

    // Returned: off the list until it is sent again, then back with a new notice.
    p6oIn(fn () => SubmissionService::returnToAuthor($sent->fresh(), $pastor, 'Please check A1'));
    expect($pending($pastor)->all())->toBe([]);
    p6oIn(fn () => SubmissionService::submit($sent->fresh(), $treasurer));
    expect($pending($pastor)->pluck('id')->all())->toBe([$sent->id])
        ->and(p6oTold($pastor))->toBe(3);
});

test('a district report needs no confirmation and tells nobody to confirm it', function () {
    $district = $this->district('Makerere');
    $pastor = $this->makeUser('district_pastor', $district);
    $associate = $this->makeUser('district_pastor', $district, Posting::ASSOCIATE_PASTOR);
    $form = p6oIn(fn () => Form::query()->where('key', 'sabbath_school_q')->firstOrFail());
    $q4 = Period::withoutGlobalScope('conference')->where('cycle', 'quarterly')->where('year', 2026)->where('number', 4)->firstOrFail();

    p6oSend($pastor, $form, $q4);
    expect(AppNotification::withoutGlobalScope('conference')->where('type', 'sign_off_waiting')->count())->toBe(0)
        ->and($this->getJson('/api/v1/sign-offs/pending', p6oH($associate))->assertOk()->json('data'))->toBe([]);
});
