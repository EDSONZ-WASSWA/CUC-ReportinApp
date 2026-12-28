<?php

use App\Models\DeviceToken;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Http;

it('registers a native device token and unregisters it again', function () {
    $user = $this->makeUser(role: 'district_pastor');
    $headers = $this->tokenHeaders($user);

    $this->postJson('/api/v1/devices', [
        'token' => 'ExponentPushToken[abc123]',
        'platform' => 'android',
    ], $headers)->assertCreated();

    $device = DeviceToken::query()->sole();
    expect($device->user_id)->toBe($user->id)->and($device->platform)->toBe('android');

    $this->deleteJson("/api/v1/devices/{$device->id}", [], $headers)->assertOk();
    expect(DeviceToken::query()->count())->toBe(0);
});

it('registers a web push subscription using the endpoint as the token', function () {
    $user = $this->makeUser(role: 'district_pastor');
    $headers = $this->tokenHeaders($user);

    $this->postJson('/api/v1/devices', [
        'token' => 'ignored',
        'platform' => 'web',
        'endpoint' => 'https://push.example.com/sub/xyz',
        'keys' => ['p256dh' => 'pub', 'auth' => 'auth'],
    ], $headers)->assertCreated();

    $device = DeviceToken::query()->sole();
    expect($device->token)->toBe('https://push.example.com/sub/xyz')
        ->and($device->keys['p256dh'])->toBe('pub');
});

it('sends Expo push through the queued job and deletes dead tokens', function () {
    $user = $this->makeUser(role: 'district_pastor');
    DeviceToken::query()->create([
        'user_id' => $user->id,
        'platform' => 'android',
        'token' => 'ExponentPushToken[dead]',
        'token_hash' => hash('sha256', 'ExponentPushToken[dead]'),
    ]);
    DeviceToken::query()->create([
        'user_id' => $user->id,
        'platform' => 'android',
        'token' => 'ExponentPushToken[live]',
        'token_hash' => hash('sha256', 'ExponentPushToken[live]'),
    ]);

    Http::fake([
        'exp.host/*' => Http::response(['data' => [
            ['status' => 'error', 'details' => ['error' => 'DeviceNotRegistered']],
            ['status' => 'ok'],
        ]]),
    ]);

    // sync queue in tests → the job runs inline.
    NotificationService::notify([$user], $user->conference_id, 'account_approved');

    Http::assertSent(fn ($r) => str_contains($r->url(), 'exp.host')
        && collect($r->data())->pluck('to')->all() === ['ExponentPushToken[dead]', 'ExponentPushToken[live]']
        // Phase 9 (Lead, 2026-12-28): every push names its notification type.
        && collect($r->data())->pluck('data.type')->unique()->all() === ['account_approved']);
    expect(DeviceToken::query()->count())->toBe(1)
        ->and(DeviceToken::query()->sole()->token)->toBe('ExponentPushToken[live]');
});

it('leaves web push tokens alone when gmp is unavailable and sends nothing', function () {
    if (extension_loaded('gmp')) {
        $this->markTestSkipped('gmp present — the disabled path does not apply here.');
    }
    $user = $this->makeUser(role: 'district_pastor');
    DeviceToken::query()->create([
        'user_id' => $user->id,
        'platform' => 'web',
        'token' => 'https://push.example.com/sub/1',
        'token_hash' => hash('sha256', 'https://push.example.com/sub/1'),
        'keys' => ['p256dh' => 'a', 'auth' => 'b'],
    ]);

    Http::fake();
    NotificationService::notify([$user], $user->conference_id, 'account_approved');

    Http::assertNothingSent();
    expect(DeviceToken::query()->count())->toBe(1);
});
