<?php

use App\Models\AppNotification;
use App\Models\Posting;
use App\Models\User;
use App\Support\Access;

function registration(array $overrides = []): array
{
    $district = test()->district('Makerere');

    return [
        'name' => 'Test Pastor',
        'phone' => '0772 123456',
        'email' => 'Test.Pastor@Example.test',
        'password' => 'Secret-pass1',
        'zone_id' => $district->zone_id,
        'district_id' => $district->id,
        'position' => 'district_pastor',
        'accept_policy' => true,
        ...$overrides,
    ];
}

it('lists every zone and district for the registration screen, including both Bungas', function () {
    $zones = $this->getJson('/api/v1/directory/registration')->assertOk()->json('conferences.0.zones');

    expect($zones)->toHaveCount(5)
        ->and(collect($zones)->sum(fn ($z) => count($z['districts'])))->toBe(41);
    $names = collect($zones)->flatMap(fn ($z) => collect($z['districts'])->pluck('name'));
    expect($names)->toContain('Bunga Central')->toContain('Bunga');
});

it('creates a pending account with a pending claim and normalised phone and email', function () {
    $this->postJson('/api/v1/auth/register', registration())->assertCreated()->assertJson(['status' => 'pending']);

    $user = User::query()->where('email', 'test.pastor@example.test')->firstOrFail();
    expect($user->status)->toBe('pending')
        ->and($user->phone)->toBe('+256772123456')
        ->and($user->policy_accepted_at)->not->toBeNull()
        ->and(Posting::withoutGlobalScopes()->where('user_id', $user->id)->value('status'))->toBe('pending');
});

it('notifies every approver of a new registration', function () {
    $secretary = $this->makeUser(Access::EXECUTIVE_SECRETARY);
    $this->postJson('/api/v1/auth/register', registration())->assertCreated();

    expect(AppNotification::query()->where('user_id', $secretary->id)->value('type'))->toBe('registration_pending');
});

it('flags a District Pastor claim on a district that already has one', function () {
    $secretary = $this->makeUser(Access::EXECUTIVE_SECRETARY);
    $this->makeUser(Access::DISTRICT_PASTOR, $this->district('Makerere'));

    $this->postJson('/api/v1/auth/register', registration())->assertCreated();

    expect(AppNotification::query()->where('user_id', $secretary->id)->value('type'))->toBe('posting_conflict');
});

it('refuses a district from another zone', function () {
    $other = $this->district('Entebbe');
    $this->postJson('/api/v1/auth/register', registration(['district_id' => $other->id]))
        ->assertStatus(422)->assertJsonPath('error.code', 'district_not_in_zone');
});

it('refuses a duplicate email or phone in the same conference', function () {
    $this->postJson('/api/v1/auth/register', registration())->assertCreated();
    $this->postJson('/api/v1/auth/register', registration(['email' => 'other@example.test']))
        ->assertStatus(409)->assertJsonPath('error.code', 'account_exists');
    $this->postJson('/api/v1/auth/register', registration(['phone' => '0700 999888', 'email' => 'TEST.pastor@example.test']))
        ->assertStatus(409);
});

it('enforces the password rule and the data policy', function (array $bad) {
    $this->postJson('/api/v1/auth/register', registration($bad))->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
})->with([
    'too short' => [['password' => 'abc123']],
    'no number' => [['password' => 'onlyletters']],
    'no letter' => [['password' => '1234567890']],
    'over 72 bytes' => [['password' => str_repeat('a1', 37)]],
    'policy not accepted' => [['accept_policy' => false]],
    'bad position' => [['position' => 'bishop']],
]);
