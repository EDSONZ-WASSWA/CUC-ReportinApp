<?php

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Church;
use App\Models\Form;
use App\Models\Posting;
use App\Models\ReportingPolicy;
use App\Models\Submission;
use App\Models\User;
use App\Notifications\SecurityNotification;
use App\Services\Forms\FormImpact;
use App\Services\ReportingRules;
use App\Support\Access;
use App\Support\CurrentConference;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/*
 * L265.8 and L265.9 after the re-review: approving a registration is announced as any account the
 * IT admin opens is (the officers' feed, the account, the district's pastors); the publish approval
 * with an empty object is a 422; publishing writes the due rule only when it changes, never over a
 * row; the feed names the officer who confirmed.
 */

function p9qH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

function p9qWithin(callable $fn): mixed
{
    return app(CurrentConference::class)->within(test()->cuc()->id, $fn);
}

/** A pending registration claiming a post in $district, as the registration screen makes one. */
function p9qPending(string $district, string $position = 'district_pastor', ?int $churchId = null, bool $zone = false): User
{
    $d = test()->district($district);
    $user = User::factory()->pending()->create(['conference_id' => $d->conference_id, 'name' => "P9Q New {$position}"]);
    p9qWithin(fn () => Posting::query()->create([
        'user_id' => $user->id, 'post_type' => Posting::TYPE_DISTRICT, 'district_id' => $d->id, 'church_id' => $churchId,
        'position' => $position, 'status' => 'pending', 'claims_zone_leadership' => $zone,
    ]));

    return $user;
}

/** Saves $definition as youth_q's draft, sends it for review and has its owner approve it. */
function p9qReviewed(User $admin, User $owner, array $definition): void
{
    $form = Form::withoutGlobalScope('conference')->where('key', 'youth_q')->firstOrFail();
    test()->putJson('/api/v1/design/forms/youth_q/draft', ['definition' => $definition], p9qH($admin))->assertOk();
    test()->postJson('/api/v1/design/forms/youth_q/submit-review', [], p9qH($admin))->assertOk();
    $draft = p9qWithin(fn () => $form->fresh()->draftVersion());
    test()->postJson("/api/v1/form-reviews/{$draft->id}/approve", ['checksum' => $draft->checksum, 'applies_to_current_period' => false], p9qH($owner))
        ->assertCreated();
}

function p9qNotes(User $user, string $type)
{
    return AppNotification::withoutGlobalScope('conference')->where('user_id', $user->id)->where('type', $type)->get();
}

beforeEach(function () {
    /** @var TestCase $this */
    Notification::fake();
    $this->admin = $this->makeUser(Access::IT_ADMIN);
    $this->secretary = $this->makeUser(Access::EXECUTIVE_SECRETARY);
});

it('puts an approved registration on the officers\' feed, tells the account, and tells the district\'s pastors (L265.8)', function () {
    /** @var TestCase $this */
    $wakiso = $this->district('Wakiso');
    $pastor = $this->makeUser(Access::DISTRICT_PASTOR, $wakiso);
    $associate = $this->makeUser(Access::ASSOCIATE_PASTOR, $wakiso, 'associate_pastor');
    $gone = $this->makeUser(Access::DISTRICT_PASTOR, $wakiso, attributes: ['status' => 'deactivated']);
    $elsewhere = $this->makeUser(Access::DISTRICT_PASTOR, $this->district('Makerere'));
    $church = p9qWithin(fn () => Church::query()->create(['district_id' => $wakiso->id, 'name' => 'P9Q Kisugu Church', 'type' => 'organised']));
    $new = p9qPending('Wakiso', 'associate_pastor', $church->id);

    $this->postJson("/api/v1/registrations/{$new->id}/approve", [], p9qH($this->admin))->assertOk();

    // The officers' feed: by the IT admin, with the district posting.
    $feed = $this->getJson('/api/v1/staff/account-changes', p9qH($this->secretary))->assertOk()->json('data');
    expect($feed)->toHaveCount(1)
        ->and($feed[0])->toMatchArray([
            'change' => 'registration_approved', 'by' => ['id' => $this->admin->id, 'name' => $this->admin->name], 'confirmed_by' => null,
            'posting' => ['post_type' => 'district', 'position' => 'associate_pastor', 'target' => ['type' => 'district', 'id' => $wakiso->id, 'name' => $wakiso->name]],
        ])
        ->and($feed[0]['account']['id'])->toBe($new->id);

    // The account asked to register: `account_approved` is its one notice (no "changed by the IT admin").
    expect(p9qNotes($new, 'account_approved'))->toHaveCount(1)
        ->and(p9qNotes($new, 'account_changed_by_admin'))->toHaveCount(0);
    Notification::assertNotSentTo($new, SecurityNotification::class);

    // The district's pastors, in the app: the name, the post and the church; nobody else.
    foreach ([$pastor, $associate] as $colleague) {
        $note = p9qNotes($colleague, 'registration_approved_in_district')->sole();
        expect($note->data)->toBe(['user_id' => $new->id, 'district_id' => $wakiso->id])
            ->and($note->body)->toContain($new->name)->toContain('associate pastor')->toContain($wakiso->name)->toContain($church->name);
    }
    foreach ([$gone, $elsewhere, $new, $this->secretary] as $other) {
        expect(p9qNotes($other, 'registration_approved_in_district'))->toHaveCount(0);
    }
});

it('announces the zone posting of a zone-leadership claim, and names no church when the claim has none (L265.8)', function () {
    /** @var TestCase $this */
    $makerere = $this->district('Makerere');
    $pastor = $this->makeUser(Access::ASSOCIATE_PASTOR, $makerere, 'associate_pastor');
    $new = p9qPending('Makerere', zone: true);

    $this->postJson("/api/v1/registrations/{$new->id}/approve", [], p9qH($this->admin))->assertOk();

    $feed = collect($this->getJson('/api/v1/staff/account-changes', p9qH($this->secretary))->assertOk()->json('data'));
    expect($feed->pluck('change')->all())->toBe(['registration_approved', 'posting_changed'])
        ->and($feed[1]['posting']['post_type'])->toBe('zone')
        ->and($feed[1]['posting']['target'])->toMatchArray(['type' => 'zone', 'id' => $makerere->zone_id])
        ->and($feed[0]['posting']['target']['id'])->toBe($makerere->id);
    expect(p9qNotes($new, 'account_changed_by_admin')->pluck('data')->all())->toBe([['change' => 'posting_changed']]);
    $note = p9qNotes($pastor, 'registration_approved_in_district')->sole();
    expect($note->body)->toBe(__('cuc.notifications.registration_approved_in_district.body', [
        'name' => $new->name, 'role' => 'district pastor', 'district' => $makerere->name, 'church' => '',
    ]));
});

it('leaves a treasurer\'s approval by the district\'s pastor as it was: no feed entry, no district notice (L265.8)', function () {
    /** @var TestCase $this */
    $wakiso = $this->district('Wakiso');
    $pastor = $this->makeUser(Access::DISTRICT_PASTOR, $wakiso);
    $associate = $this->makeUser(Access::ASSOCIATE_PASTOR, $wakiso, 'associate_pastor');
    $church = p9qWithin(fn () => Church::query()->create(['district_id' => $wakiso->id, 'name' => 'P9Q Kisugu Church', 'type' => 'organised']));
    $treasurer = User::factory()->pending()->create(['conference_id' => $wakiso->conference_id]);
    p9qWithin(fn () => Posting::query()->create([
        'user_id' => $treasurer->id, 'post_type' => Posting::TYPE_CHURCH, 'district_id' => $wakiso->id, 'church_id' => $church->id,
        'position' => Posting::CHURCH_TREASURER, 'status' => 'pending',
    ]));

    $this->postJson("/api/v1/treasurer-registrations/{$treasurer->id}/approve", [], p9qH($pastor))->assertOk();

    expect($treasurer->fresh()->status)->toBe('approved');
    $this->getJson('/api/v1/staff/account-changes', p9qH($this->secretary))->assertOk()->assertJsonCount(0, 'data');
    expect(p9qNotes($associate, 'registration_approved_in_district'))->toHaveCount(0)
        ->and(p9qNotes($treasurer, 'account_changed_by_admin'))->toHaveCount(0);
});

it('answers 422 for an empty approval, and writes the due rule only when it changes, never over a row (L265.9)', function () {
    /** @var TestCase $this */
    $form = Form::withoutGlobalScope('conference')->where('key', 'youth_q')->firstOrFail();
    $definition = p9qWithin(fn () => $form->currentVersion->definition);
    $owner = $this->makeUser(Access::DEPARTMENTAL_DIRECTOR);
    $this->postToUnit($owner, 'youth_chaplaincy_music');
    $approve = function (array $definition) use ($form, $owner) {
        $this->putJson('/api/v1/design/forms/youth_q/draft', ['definition' => $definition], p9qH($this->admin))->assertOk();
        $this->postJson('/api/v1/design/forms/youth_q/submit-review', [], p9qH($this->admin))->assertOk();
        $draft = p9qWithin(fn () => $form->fresh()->draftVersion());
        $this->postJson("/api/v1/form-reviews/{$draft->id}/approve", ['checksum' => $draft->checksum, 'applies_to_current_period' => false], p9qH($owner))
            ->assertCreated();
    };
    $rows = fn () => p9qWithin(fn () => ReportingPolicy::query()->where('scope', 'form')->where('form_id', $form->id)->where('key', 'due_rule')->get());

    $next = ['applies_from' => null, 'due_rule' => ['offset_days' => 12]] + $definition;
    $approve($next);
    // An empty or partial approval object is a 422, not a 500.
    $this->postJson('/api/v1/design/forms/youth_q/publish', ['approval' => (object) []], p9qH($this->admin))
        ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');

    // A row is already on the day the change would take effect, with its own approval: it is
    // withdrawn with its approval kept, and a new row holds the new rule.
    $from = $this->getJson('/api/v1/design/forms/youth_q/impact', p9qH($this->admin))->assertOk()->json('due_rule.effective_from');
    $old = p9qWithin(fn () => ReportingPolicy::query()->updateOrCreate(
        ['scope' => 'form', 'cycle' => null, 'form_id' => $form->id, 'key' => 'due_rule', 'effective_from' => $from],
        ['value' => ['type' => 'days_after_end', 'days' => 20], 'approved_by' => 'Old Committee', 'approval_reference' => 'OLD 1', 'approved_on' => '2026-01-05'],
    ));
    $before = $rows()->count();
    $approval = ['by' => 'Executive Committee', 'reference' => 'EXCOM 12', 'on' => now()->subDay()->toDateString()];
    $this->postJson('/api/v1/design/forms/youth_q/publish', ['approval' => $approval], p9qH($this->admin))->assertOk();

    $kept = p9qWithin(fn () => ReportingPolicy::withTrashed()->find($old->id));
    expect($kept->trashed())->toBeTrue()
        ->and([$kept->value['days'], $kept->approved_by, $kept->approval_reference, $kept->approved_on?->toDateString()])->toBe([20, 'Old Committee', 'OLD 1', '2026-01-05']);
    $new = $rows()->first(fn (ReportingPolicy $r) => $r->effective_from->toDateString() === $from);
    expect($new->id)->not->toBe($old->id)
        ->and($new->value)->toBe(['type' => 'days_after_end', 'days' => 12])
        ->and([$new->approved_by, $new->approval_reference])->toBe(['Executive Committee', 'EXCOM 12'])
        ->and($rows()->count())->toBe($before);
    $entry = AuditLog::query()->where('action', 'reporting_policy.update')->where('subject_id', (string) $new->id)->sole();
    expect($entry->meta['superseded_id'])->toBe($old->id)->and($entry->meta['before'])->toBe(['type' => 'days_after_end', 'days' => 20]);

    // The same rule again: no approval needed, and no row written.
    $ids = $rows()->pluck('id')->all();
    $approve(['requires_sign_off' => ! ($definition['requires_sign_off'] ?? false)] + $next);
    $this->postJson('/api/v1/design/forms/youth_q/publish', [], p9qH($this->admin))->assertOk();
    expect($rows()->pluck('id')->all())->toBe($ids);
});

it('names the officer who confirmed a seat on the feed (L265.9)', function () {
    /** @var TestCase $this */
    $president = $this->makeUser(Access::PRESIDENT);
    $holder = $this->makeUser(Access::DISTRICT_PASTOR, $this->district('Masaka'));
    $seat = $this->postJson('/api/v1/admin/assistants', ['user_id' => $holder->id, 'officer_user_id' => $president->id], p9qH($this->admin))
        ->assertCreated()->json('assistant.id');
    $this->postJson("/api/v1/assistant-seats/{$seat}/confirm", [], p9qH($president))->assertOk();
    $this->postJson("/api/v1/admin/users/{$holder->id}/reset-password", [], p9qH($this->admin))->assertOk();

    $feed = $this->getJson('/api/v1/staff/account-changes', p9qH($this->secretary))->assertOk()->json('data');
    expect(array_column($feed, 'change'))->toBe(['password_reset', 'assistant_seated'])
        ->and($feed[1]['confirmed_by'])->toBe(['id' => $president->id, 'name' => $president->name])
        ->and($feed[0]['confirmed_by'])->toBeNull();
});

it('gives a form with no reports its new due rule from the current period, so it governs today over an older own row', function () {
    /** @var TestCase $this */
    $form = Form::withoutGlobalScope('conference')->where('key', 'youth_q')->firstOrFail();
    expect(Submission::withoutGlobalScope('conference')->where('form_id', $form->id)->exists())->toBeFalse();
    $definition = p9qWithin(fn () => $form->currentVersion->definition);
    $owner = $this->makeUser(Access::DEPARTMENTAL_DIRECTOR);
    $this->postToUnit($owner, 'youth_chaplaincy_music');
    $current = p9qWithin(fn () => FormImpact::currentPeriod($form->cycle, $form->conference_id));
    // Two own rows already: one from the start, and a later one in force today.
    foreach (['2000-01-01' => 20, '2020-01-01' => 25] as $on => $days) {
        p9qWithin(fn () => ReportingPolicy::query()->updateOrCreate(
            ['scope' => 'form', 'cycle' => null, 'form_id' => $form->id, 'key' => 'due_rule', 'effective_from' => $on],
            ['value' => ['type' => 'days_after_end', 'days' => $days]],
        ));
    }

    p9qReviewed($this->admin, $owner, ['applies_from' => null, 'due_rule' => ['offset_days' => 12]] + $definition);
    $impact = $this->getJson('/api/v1/design/forms/youth_q/impact', p9qH($this->admin))->assertOk()->json();
    expect($impact['due_rule_changes'])->toBeTrue()
        ->and($impact['due_rule']['effective_from'])->toBe($current->starts_on->toDateString())
        ->and($impact['due_rule']['in_force'])->toBe(['type' => 'days_after_end', 'days' => 25]);
    $this->postJson('/api/v1/design/forms/youth_q/publish', ['approval' => ['by' => 'Executive Committee', 'reference' => 'EXCOM 13', 'on' => now()->subDay()->toDateString()]],
        p9qH($this->admin))->assertOk();

    app()->forgetInstance(ReportingRules::class);
    expect(p9qWithin(fn () => $form->fresh()->dueOn($current)->toDateString()))->toBe($current->ends_on->copy()->addDays(12)->toDateString());
    $rows = p9qWithin(fn () => ReportingPolicy::query()->where('scope', 'form')->where('form_id', $form->id)->where('key', 'due_rule')
        ->orderBy('effective_from')->get()->map(fn (ReportingPolicy $r) => [$r->effective_from->toDateString(), $r->value['days']])->all());
    expect($rows)->toBe([['2000-01-01', 20], ['2020-01-01', 25], [$current->starts_on->toDateString(), 12]]);
});

it('supersedes a row on the same day on every policy write, keeping its value and approval (L265.9, D55)', function () {
    /** @var TestCase $this */
    $headers = p9qH($this->admin);
    $first = ['by' => 'Executive Committee', 'reference' => 'EXCOM 1', 'on' => now()->subDays(2)->toDateString()];
    $second = ['by' => 'Executive Committee', 'reference' => 'EXCOM 2', 'on' => now()->subDay()->toDateString()];
    $body = ['scope' => 'cycle', 'cycle' => 'monthly', 'key' => 'edit_window_hours'];

    $old = $this->putJson('/api/v1/admin/reporting-policies', $body + ['value' => 24, 'approval' => $first], $headers)->assertOk()->json('policy.id');
    $new = $this->putJson('/api/v1/admin/reporting-policies', $body + ['value' => 48, 'approval' => $second], p9qH($this->admin))->assertOk()->json('policy.id');
    expect($new)->not->toBe($old);
    $kept = ReportingPolicy::withoutGlobalScope('conference')->withTrashed()->findOrFail($old);
    expect($kept->trashed())->toBeTrue()->and([$kept->value, $kept->approval_reference])->toBe([24, 'EXCOM 1']);
    expect(ReportingPolicy::withoutGlobalScope('conference')->findOrFail($new)->only(['value', 'approval_reference']))->toBe(['value' => 48, 'approval_reference' => 'EXCOM 2']);
    $entry = AuditLog::query()->where('action', 'reporting_policy.update')->where('subject_id', (string) $new)->sole();
    expect($entry->meta)->toMatchArray(['superseded_id' => $old, 'before' => 24, 'after' => 48]);

    // The settings shortcut writes the cycles' due rules the same way.
    $dueRows = fn () => ReportingPolicy::withoutGlobalScope('conference')->withTrashed()->where('scope', 'cycle')->where('key', 'due_rule')
        ->where('note', 'Set on the settings screen')->get();
    $this->putJson('/api/v1/admin/settings', ['due_offset_days' => 8, 'approval' => $first], p9qH($this->admin))->assertOk();
    $this->putJson('/api/v1/admin/settings', ['due_offset_days' => 9, 'approval' => $second], p9qH($this->admin))->assertOk();
    $rows = $dueRows();
    expect($rows->whereNotNull('deleted_at')->pluck('approval_reference')->unique()->values()->all())->toBe(['EXCOM 1'])
        ->and($rows->whereNull('deleted_at')->pluck('approval_reference')->unique()->values()->all())->toBe(['EXCOM 2'])
        ->and($rows->whereNull('deleted_at')->count())->toBe($rows->whereNotNull('deleted_at')->count());
});
