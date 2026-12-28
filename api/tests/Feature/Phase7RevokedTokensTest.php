<?php

use App\Models\Conference;
use App\Models\Posting;
use App\Models\RevokedToken;
use App\Models\User;
use App\Support\CurrentConference;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Auth;

/*
 * L207.1: deactivating or rejecting an account deletes its tokens and keeps each one's hash, so a
 * device still bearing one gets `401 account_deactivated` or `account_rejected` and wipes that
 * person's data. Every other unauthenticated request keeps the plain 401; the records are pruned
 * after 180 days and carry their conference.
 */

beforeEach(function () {
    $this->admin = $this->makeUser('it_admin');
});

/** GET /me with a raw bearer token (null: no header), the guard forgotten first. */
function p7tMe(?string $token)
{
    Auth::forgetGuards();

    return test()->getJson('/api/v1/me', $token === null ? [] : ['Authorization' => "Bearer {$token}"]);
}

function p7tAdmin(): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders(test()->admin);
}

test('a deactivated user\'s old tokens answer 401 account_deactivated; each is recorded with its conference', function () {
    $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    [$phone, $laptop] = [$pastor->createToken('phone')->plainTextToken, $pastor->createToken('laptop')->plainTextToken];
    p7tMe($phone)->assertOk();

    $this->postJson("/api/v1/admin/users/{$pastor->id}/deactivate", [], p7tAdmin())->assertOk();
    foreach ([$phone, $laptop] as $token) {
        p7tMe($token)->assertUnauthorized()->assertJsonPath('error.code', 'account_deactivated')
            ->assertJsonPath('error.message', __('cuc.errors.account_deactivated'));
    }
    $records = RevokedToken::withoutGlobalScope('conference')->where('user_id', $pastor->id)->get();
    expect($records)->toHaveCount(2)
        ->and($records->pluck('reason')->unique()->all())->toBe(['deactivated'])
        ->and($records->pluck('conference_id')->unique()->all())->toBe([$pastor->conference_id])
        ->and($records->pluck('token_hash')->sort()->values()->all())
        ->toBe(collect([$phone, $laptop])->map(fn ($t) => hash('sha256', explode('|', $t, 2)[1]))->sort()->values()->all())
        ->and($pastor->tokens()->count())->toBe(0);

    // Reactivated, the account's old tokens are a plain 401: its data stays on the device.
    $this->postJson("/api/v1/admin/users/{$pastor->id}/reactivate", [], p7tAdmin())->assertOk();
    p7tMe($phone)->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
});

test('a rejected registration\'s token answers 401 account_rejected', function () {
    $district = $this->district('Matugga');
    $pending = User::factory()->pending()->create(['conference_id' => $district->conference_id]);
    app(CurrentConference::class)->within($district->conference_id, fn () => Posting::query()->create([
        'user_id' => $pending->id, 'district_id' => $district->id, 'position' => 'district_pastor', 'status' => 'pending',
    ]));
    $token = $pending->createToken('phone')->plainTextToken;

    $this->postJson("/api/v1/registrations/{$pending->id}/reject", ['reason' => 'Unknown to the office'], p7tAdmin())->assertOk();
    p7tMe($token)->assertUnauthorized()->assertJsonPath('error.code', 'account_rejected');
    expect(RevokedToken::withoutGlobalScope('conference')->where('user_id', $pending->id)->value('reason'))->toBe('rejected')
        ->and($pending->tokens()->count())->toBe(0);
});

test('a random, a never-issued or a missing token keeps the plain 401, exactly as before', function () {
    $plain = p7tMe(null)->assertUnauthorized()->json();
    expect($plain)->toBe(['error' => ['code' => 'unauthenticated', 'message' => __('cuc.errors.unauthenticated'), 'details' => null]]);
    foreach (['999999|'.str_repeat('a', 40), 'no-bar-token', '1|'] as $token) {
        expect(p7tMe($token)->assertUnauthorized()->json())->toBe($plain);
    }
});

test('a password reset and a sign-out leave a plain 401', function () {
    $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    $reset = $pastor->createToken('phone')->plainTextToken;
    $this->postJson("/api/v1/admin/users/{$pastor->id}/reset-password", [], p7tAdmin())->assertOk();
    p7tMe($reset)->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');

    $other = $this->makeUser('district_pastor', $this->district('Wakiso'));
    $session = $other->createToken('phone')->plainTextToken;
    Auth::forgetGuards();
    $this->postJson('/api/v1/auth/logout', [], ['Authorization' => "Bearer {$session}"])->assertOk();
    p7tMe($session)->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    expect(RevokedToken::withoutGlobalScope('conference')->whereIn('user_id', [$pastor->id, $other->id])->count())->toBe(0);
});

test('the daily prune deletes records older than 180 days and keeps newer ones', function () {
    $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    $other = Conference::query()->create(['name' => 'Other Conference P7T', 'slug' => 'other-p7t']);
    $record = fn (int $conferenceId, int $daysAgo) => RevokedToken::withoutGlobalScope('conference')->create([
        'conference_id' => $conferenceId, 'user_id' => $pastor->id, 'token_hash' => hash('sha256', (string) random_int(1, PHP_INT_MAX)),
        'reason' => 'deactivated', 'revoked_at' => now()->subDays($daysAgo),
    ]);
    $old = [$record($pastor->conference_id, 181), $record($other->id, 200)];
    $kept = [$record($pastor->conference_id, 179), $record($other->id, 1)];

    $this->artisan('model:prune', ['--model' => [RevokedToken::class]])->assertSuccessful();
    $left = RevokedToken::withoutGlobalScope('conference')->pluck('id')->all();
    expect($left)->toContain($kept[0]->id, $kept[1]->id)->not->toContain($old[0]->id, $old[1]->id);

    // Scheduled daily, beside the other jobs (one cron line runs schedule:run).
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'model:prune')
        && str_contains((string) $e->command, 'RevokedToken'));
    expect($event)->not->toBeNull()->and($event->expression)->toEndWith('* * *');
});

test('tenant: a record carries its conference and is seen only within it', function () {
    $pastor = $this->makeUser('district_pastor', $this->district('Makerere'));
    $pastor->createToken('phone');
    $this->postJson("/api/v1/admin/users/{$pastor->id}/deactivate", [], p7tAdmin())->assertOk();
    $other = Conference::query()->create(['name' => 'Other Conference P7T2', 'slug' => 'other-p7t2']);

    expect(app(CurrentConference::class)->within($pastor->conference_id, fn () => RevokedToken::query()->where('user_id', $pastor->id)->count()))->toBe(1)
        ->and(app(CurrentConference::class)->within($other->id, fn () => RevokedToken::query()->where('user_id', $pastor->id)->count()))->toBe(0)
        ->and(RevokedToken::withoutGlobalScope('conference')->where('user_id', $pastor->id)->value('conference_id'))->toBe($pastor->conference_id);
});
