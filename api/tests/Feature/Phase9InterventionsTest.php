<?php

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Intervention;
use App\Models\Submission;
use App\Models\User;
use App\Services\Export\PaperData;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/*
 * Technical interventions (L245, D62, D69, L256.10, L256.11, L258.3): every step is audited with no
 * answers in any entry, a look after revoke or expiry is refused, names are hidden in the paper
 * view (with no verify code and no QR), the lists are paged in SQL and the object carries what
 * the screens read.
 */

function p9iH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

beforeEach(function () {
    /** @var TestCase $this */
    $this->place = $this->district('Bunga Central');
    $this->admin = $this->makeUser('it_admin');
    // The sabbath_school_q recipients (D27): the Personal Ministries unit.
    $this->recipient = $this->makeUser('departmental_director');
    $this->postToUnit($this->recipient, 'personal_ministry_amr_men');
    $this->report = sentinelReport($this->place, 'SENTINEL-I');
    $this->ask = fn (?Submission $s = null) => $this->postJson('/api/v1/interventions',
        ['submission_id' => ($s ?? $this->report)->id, 'reason' => 'The totals do not add up'], p9iH($this->admin))->assertCreated()->json('intervention');
    $this->noAnswers = function () {
        $text = json_encode(AuditLog::query()->where('action', 'like', 'intervention.%')->pluck('meta'));
        expect($text)->not->toContain(SENTINEL_MEMBER)->not->toContain((string) SENTINEL_AMOUNT)->not->toContain('answers');
    };
});

it('carries the subject, places, decider, views and the caller\'s actions on every answer (L245.1, L258.3)', function () {
    /** @var TestCase $this */
    $made = ($this->ask)();
    expect(array_keys($made))->toBe(['id', 'status', 'submission', 'requester', 'requester_kind', 'reason', 'decided_by', 'decided_at',
        'decision_note', 'grant_hours', 'expires_at', 'requested_at', 'views', 'can'])
        ->and($made['submission'])->toMatchArray([
            'id' => $this->report->id, 'reference_no' => 'SENTINEL-I', 'period_id' => $this->report->period_id,
            'subject' => ['type' => 'district', 'id' => $this->place->id, 'name' => $this->place->name],
            'district' => ['id' => $this->place->id, 'name' => $this->place->name],
        ])
        ->and($made['submission']['zone']['id'])->toBe($this->place->zone_id)
        ->and($made['views'])->toBe(['count' => 0, 'last_at' => null])
        ->and($made['can'])->toBe(['approve' => false, 'refuse' => false, 'revoke' => false, 'withdraw' => true, 'open' => false]);

    $seen = $this->getJson("/api/v1/interventions/{$made['id']}", p9iH($this->recipient))->assertOk()->json('intervention');
    expect($seen['can'])->toBe(['approve' => true, 'refuse' => true, 'revoke' => false, 'withdraw' => false, 'open' => false]);

    $approved = $this->postJson("/api/v1/interventions/{$made['id']}/approve", ['hours' => 4], p9iH($this->recipient))->assertOk()->json('intervention');
    expect($approved['decided_by'])->toBe(['id' => $this->recipient->id, 'name' => $this->recipient->name])
        ->and($approved['grant_hours'])->toBe(4)
        ->and($approved['can'])->toMatchArray(['approve' => false, 'revoke' => true]);
    $this->getJson("/api/v1/interventions/{$made['id']}/report", p9iH($this->admin))->assertOk();
    $mine = $this->getJson("/api/v1/interventions/{$made['id']}", p9iH($this->admin))->assertOk()->json('intervention');
    expect($mine['can'])->toMatchArray(['open' => true, 'withdraw' => false])
        ->and($mine['views']['count'])->toBe(1)->and($mine['views']['last_at'])->not->toBeNull();

    // Anyone else: it does not exist.
    $other = $this->makeUser('district_pastor', $this->place);
    $this->getJson("/api/v1/interventions/{$made['id']}", p9iH($other))->assertNotFound();
    $this->getJson("/api/v1/interventions/{$made['id']}/views", p9iH($other))->assertNotFound();
    $president = $this->makeUser('president');
    $this->getJson("/api/v1/interventions/{$made['id']}", p9iH($president))->assertNotFound();
});

it('lists by scope and status in SQL, paged as {data, meta} (L245.1)', function () {
    /** @var TestCase $this */
    $first = ($this->ask)();
    $second = ($this->ask)(sentinelReport($this->district('Makerere'), 'SENTINEL-I2'));
    $third = ($this->ask)(sentinelReport($this->district('Masaka'), 'SENTINEL-I3'));
    $this->postJson("/api/v1/interventions/{$second['id']}/refuse", ['note' => 'Not now'], p9iH($this->recipient))->assertOk();
    $this->postJson("/api/v1/interventions/{$third['id']}/approve", ['hours' => 2], p9iH($this->recipient))->assertOk();

    $ids = fn (User $u, string $q) => collect($this->getJson('/api/v1/interventions?'.$q, p9iH($u))->assertOk()->json('data'))->pluck('id')->all();
    expect($ids($this->admin, 'scope=mine'))->toBe([$third['id'], $second['id'], $first['id']])
        ->and($ids($this->admin, 'scope=to_decide'))->toBe([])
        ->and($ids($this->recipient, 'scope=to_decide'))->toBe([$third['id'], $second['id'], $first['id']])
        ->and($ids($this->recipient, 'scope=mine'))->toBe([])
        ->and($ids($this->recipient, 'scope=to_decide&status=pending'))->toBe([$first['id']])
        ->and($ids($this->recipient, 'pending=1'))->toBe([$first['id']])
        ->and($ids($this->recipient, 'status=refused'))->toBe([$second['id']])
        ->and($ids($this->recipient, 'status=approved'))->toBe([$third['id']]);

    // A grant whose end has passed is listed as expired before the nightly task marks it.
    Intervention::query()->whereKey($third['id'])->update(['expires_at' => now()->subMinute()]);
    expect($ids($this->recipient, 'status=approved'))->toBe([])->and($ids($this->recipient, 'status=expired'))->toBe([$third['id']]);

    $page = $this->getJson('/api/v1/interventions?scope=to_decide&per_page=1&page=2', p9iH($this->recipient))->assertOk()->json();
    expect($page['meta'])->toBe(['current_page' => 2, 'last_page' => 3, 'per_page' => 1, 'total' => 3])
        ->and(array_column($page['data'], 'id'))->toBe([$second['id']]);
    $this->getJson('/api/v1/interventions?scope=all', p9iH($this->recipient))->assertUnprocessable();
    $this->getJson('/api/v1/interventions?status=cancelled', p9iH($this->recipient))->assertUnprocessable();
});

it('audits request, approve, view, revoke, and refuses a look after the revoke; the requester is told of each decision (L256.11, G9)', function () {
    /** @var TestCase $this */
    $made = ($this->ask)();
    $asked = AppNotification::withoutGlobalScope('conference')->where('user_id', $this->recipient->id)->where('type', 'intervention_requested')->sole();
    expect($asked->data)->toBe(['intervention_id' => $made['id']]);

    $this->postJson("/api/v1/interventions/{$made['id']}/approve", ['hours' => 4], p9iH($this->recipient))->assertOk();
    $this->getJson("/api/v1/interventions/{$made['id']}/report", p9iH($this->admin))->assertOk();
    $this->getJson("/api/v1/interventions/{$made['id']}/paper", p9iH($this->admin))->assertOk();
    $this->postJson("/api/v1/interventions/{$made['id']}/revoke", [], p9iH($this->recipient))->assertOk()->assertJsonPath('intervention.status', 'revoked');
    $this->getJson("/api/v1/interventions/{$made['id']}/report", p9iH($this->admin))->assertUnprocessable()->assertJsonPath('error.code', 'intervention_not_live');
    $this->getJson("/api/v1/interventions/{$made['id']}/paper", p9iH($this->admin))->assertUnprocessable()->assertJsonPath('error.code', 'intervention_not_live');

    $told = AppNotification::withoutGlobalScope('conference')->where('user_id', $this->admin->id)->where('type', 'intervention_decided')->orderBy('id')->pluck('data')->all();
    expect($told)->toBe([
        ['intervention_id' => $made['id'], 'decision' => 'approved'], ['intervention_id' => $made['id'], 'decision' => 'revoked'],
    ]);
    expect(AuditLog::query()->where('action', 'like', 'intervention.%')->orderBy('id')->pluck('action')->all())
        ->toBe(['intervention.request', 'intervention.approve', 'intervention.view', 'intervention.view', 'intervention.revoke']);
    expect(AuditLog::query()->where('action', 'intervention.view')->orderBy('id')->get()->map(fn (AuditLog $a) => $a->meta['format'])->all())
        ->toBe(['report', 'paper']);
    $views = $this->getJson("/api/v1/interventions/{$made['id']}/views", p9iH($this->recipient))->assertOk()->json('data');
    expect(array_column($views, 'format'))->toBe(['paper', 'report'])
        ->and($views[0]['by'])->toBe(['id' => $this->admin->id, 'name' => $this->admin->name]);
    ($this->noAnswers)();
});

it('audits refuse and withdraw; only the requester withdraws, only while pending (L245.1)', function () {
    /** @var TestCase $this */
    $refused = ($this->ask)();
    $this->postJson("/api/v1/interventions/{$refused['id']}/refuse", ['note' => 'Ask the pastor first'], p9iH($this->recipient))
        ->assertOk()->assertJsonPath('intervention.decision_note', 'Ask the pastor first');
    $this->postJson("/api/v1/interventions/{$refused['id']}/withdraw", [], p9iH($this->admin))->assertStatus(409)->assertJsonPath('error.code', 'not_pending');

    $made = ($this->ask)();
    $this->postJson("/api/v1/interventions/{$made['id']}/withdraw", [], p9iH($this->recipient))->assertForbidden();
    $this->postJson("/api/v1/interventions/{$made['id']}/withdraw", [], p9iH($this->admin))->assertOk()
        ->assertJsonPath('intervention.status', 'withdrawn')->assertJsonPath('intervention.can.withdraw', false);
    $this->postJson("/api/v1/interventions/{$made['id']}/approve", ['hours' => 4], p9iH($this->recipient))->assertStatus(409);

    expect(AuditLog::query()->where('action', 'intervention.refuse')->sole()->user_id)->toBe($this->recipient->id)
        ->and(AuditLog::query()->where('action', 'intervention.withdraw')->sole()->meta)->toBe(['submission_id' => $this->report->id]);
    ($this->noAnswers)();
});

it('expires ended grants nightly, audited with no user, and refuses a look after (L245.1)', function () {
    /** @var TestCase $this */
    $made = ($this->ask)();
    $this->postJson("/api/v1/interventions/{$made['id']}/approve", ['hours' => 1], p9iH($this->recipient))->assertOk();
    $live = ($this->ask)(sentinelReport($this->district('Makerere'), 'SENTINEL-I4'));
    $this->postJson("/api/v1/interventions/{$live['id']}/approve", ['hours' => 5], p9iH($this->recipient))->assertOk();

    $this->travel(2)->hours();
    expect(Artisan::call('interventions:expire'))->toBe(0);
    expect(Intervention::query()->find($made['id'])->status)->toBe('expired')
        ->and(Intervention::query()->find($live['id'])->status)->toBe('approved');
    $entry = AuditLog::query()->where('action', 'intervention.expire')->sole();
    expect($entry->user_id)->toBeNull()->and($entry->subject_id)->toBe((string) $made['id']);
    $this->getJson("/api/v1/interventions/{$made['id']}/paper", p9iH($this->admin))->assertUnprocessable();
    // Run again: nothing more.
    Artisan::call('interventions:expire');
    expect(AuditLog::query()->where('action', 'intervention.expire')->count())->toBe(1);
    ($this->noAnswers)();
});

it('serves the paper view with names hidden, the figures kept, no verify code or QR, never stored (L245.3, L256.10, D69)', function () {
    /** @var TestCase $this */
    $made = ($this->ask)();
    $this->getJson("/api/v1/interventions/{$made['id']}/paper", p9iH($this->admin))->assertUnprocessable();
    $this->postJson("/api/v1/interventions/{$made['id']}/approve", ['hours' => 3], p9iH($this->recipient))->assertOk();

    $response = $this->getJson("/api/v1/interventions/{$made['id']}/paper", p9iH($this->admin))->assertOk();
    $paper = $response->json('paper');
    $text = (string) json_encode($paper, JSON_UNESCAPED_UNICODE);
    expect($text)->not->toContain(SENTINEL_MEMBER)->toContain('•••')
        ->and(str_contains($text, (string) SENTINEL_AMOUNT) || str_contains($text, number_format(SENTINEL_AMOUNT)))->toBeTrue()
        ->and($paper['qr'])->toBeNull()->and($paper['footer']['verify'])->toBeNull()
        ->and($paper['read_only'])->toBeTrue()->and($paper['expires_at'])->toBe(Intervention::query()->find($made['id'])->expires_at->toIso8601String())
        ->and($paper['model'])->toBe(PaperData::MODEL)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->has('ETag'))->toBeFalse();
    // The stored report keeps its names: the mask is on a copy that is never saved.
    expect(Submission::query()->find($this->report->id)->answers['gv']['member'])->toBe(SENTINEL_MEMBER);
    // Only the requester.
    $this->getJson("/api/v1/interventions/{$made['id']}/paper", p9iH($this->recipient))->assertForbidden();
    $otherAdmin = $this->makeUser('it_admin');
    $this->getJson("/api/v1/interventions/{$made['id']}/paper", p9iH($otherAdmin))->assertForbidden();
    // The look is an intervention view, not a giving read (D2).
    expect(AuditLog::query()->where('action', 'giving.view')->where('user_id', $this->admin->id)->exists())->toBeFalse();
    ($this->noAnswers)();
});
