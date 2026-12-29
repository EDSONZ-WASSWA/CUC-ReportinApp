<?php

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\MaintenanceWindow;
use App\Models\User;
use App\Services\System\Maintenance;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

require_once __DIR__.'/Phase10Helpers.php';

/*
 * Maintenance mode and the forced update (L274.3, L274.4), and the phone idle limit (L279.5).
 */

function p10mH(User $user, string $client = 'web', array $extra = []): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user, $client) + $extra;
}

it('turns maintenance on behind a confirm page, tells the IT admins, and answers 503 to everyone else (L274.3)', function () {
    /** @var TestCase $this */
    $owner = p10Owner();
    $admin = $this->makeUser('it_admin');
    $pastor = $this->makeUser('district_pastor', $this->district('Bunga Central'));
    $pastorHeaders = p10mH($pastor);
    $adminHeaders = p10mH($admin);
    p10SignIn($owner);

    p10Get('/maintenance/confirm?message_en=x')->assertRedirect(p10Url('/maintenance'))->assertSessionHasErrors('message_en');
    p10Get('/maintenance/confirm?message_en=Upgrading%20the%20server&expected_end_at=2026-11-15T12:00')->assertOk()
        ->assertSee('Upgrading the server')->assertSee('action="/maintenance"', false);
    expect(MaintenanceWindow::query()->count())->toBe(0);

    p10Post('/maintenance', ['message_en' => 'Upgrading the server', 'message_lg' => 'Tukola ku server', 'expected_end_at' => '2026-11-15T12:00'])
        ->assertRedirect(p10Url('/maintenance'));
    $window = MaintenanceWindow::query()->sole();
    expect($window->started_by)->toBe($owner->id)->and($window->expected_end_at->utc()->format('Y-m-d H:i'))->toBe('2026-11-15 09:00')
        ->and(p10Audits('portal.maintenance_on')[0]['meta'])->toBe(['window_id' => $window->id]);
    $told = AppNotification::withoutGlobalScope('conference')->where('user_id', $admin->id)->where('type', 'maintenance_started')->sole();
    expect($told->body)->toContain('Upgrading the server')->toContain('2026-11-15 12:00')
        ->and(AppNotification::withoutGlobalScope('conference')->where('user_id', $pastor->id)->count())->toBe(0);

    Auth::forgetGuards();
    $refused = $this->getJson('/api/v1/me', $pastorHeaders)->assertStatus(503)->assertJsonPath('error.code', 'maintenance')
        ->assertJsonPath('error.details.message', ['en' => 'Upgrading the server', 'lg' => 'Tukola ku server'])
        ->assertJsonPath('error.message', 'Upgrading the server');
    expect($refused->headers->get('Retry-After'))->toBe('60')
        ->and($refused->json('error.details.expected_end_at'))->toStartWith('2026-11-15T09:00');

    // What the maintenance screen needs still answers; the IT admin and the owners work as usual.
    Auth::forgetGuards();
    $this->getJson('/api/v1/config', $pastorHeaders)->assertOk()->assertJsonPath('maintenance.message.en', 'Upgrading the server');
    Auth::forgetGuards();
    $this->getJson('/api/v1/me', $adminHeaders)->assertOk();
    Auth::forgetGuards();
    $this->postJson('/api/v1/auth/logout', [], $pastorHeaders)->assertSuccessful();

    // Sign-in: the right password of an account maintenance does not exempt answers 503, a wrong one 401.
    Auth::forgetGuards();
    $this->postJson('/api/v1/auth/login', ['identifier' => $pastor->email, 'password' => 'nope-wrong1'])->assertUnauthorized();
    $this->postJson('/api/v1/auth/login', ['identifier' => $pastor->email, 'password' => 'password'])->assertStatus(503)
        ->assertJsonPath('error.code', 'maintenance');
    expect(PersonalAccessToken::query()->where('tokenable_id', $pastor->id)->count())->toBe(0);
    Auth::forgetGuards();
    $this->signIn($admin, 'password');

    // The portal is not behind maintenance; turning it off tells the IT admins again.
    p10Get('/maintenance')->assertOk()->assertSee(__('owner.maintenance.is_on'));
    p10Get('/maintenance/confirm?off=1')->assertOk()->assertSee('action="/maintenance/off"', false);
    p10Post('/maintenance/off')->assertRedirect(p10Url('/maintenance'));
    expect($window->fresh()->ended_by)->toBe($owner->id)->and(Maintenance::current())->toBeNull()
        ->and(p10Audits('portal.maintenance_off')[0]['meta'])->toBe(['window_id' => $window->id])
        ->and(AppNotification::withoutGlobalScope('conference')->where('user_id', $admin->id)->where('type', 'maintenance_ended')->count())->toBe(1);
    Auth::forgetGuards();
    $this->getJson('/api/v1/me', p10mH($pastor))->assertOk();
    $this->getJson('/api/v1/config')->assertOk()->assertJsonPath('maintenance', null);
    expect(AuditLog::query()->where('action', 'portal.maintenance_on')->count())->toBe(1);
});

it('asks a phone app below the minimum version of its platform to update, never the web or an unknown version (L274.4)', function () {
    /** @var TestCase $this */
    p10Setting('app.min_version.android', '1.4.0');
    p10Setting('app.store_url.android', 'https://play.google.com/store/apps/details?id=org.cuc.reports');
    $pastor = $this->makeUser('district_pastor', $this->district('Bunga Central'));

    $old = $this->getJson('/api/v1/me', p10mH($pastor, 'android', ['X-App-Client' => 'android', 'X-App-Version' => '1.3.9+40']))->assertStatus(426)
        ->assertJsonPath('error.code', 'update_required')
        ->assertJsonPath('error.details', ['min_version' => '1.4.0', 'store_url' => 'https://play.google.com/store/apps/details?id=org.cuc.reports']);
    expect($old->json('error.message'))->toBe(__('cuc.errors.update_required'));
    $this->getJson('/api/v1/me', p10mH($pastor, 'android', ['X-App-Client' => 'android', 'X-App-Version' => '1.4.0']))->assertOk();
    $this->getJson('/api/v1/me', p10mH($pastor, 'android', ['X-App-Client' => 'android', 'X-App-Version' => '1.10.0']))->assertOk();
    $this->getJson('/api/v1/me', p10mH($pastor, 'ios', ['X-App-Client' => 'ios', 'X-App-Version' => '1.0.0']))->assertOk();
    $this->getJson('/api/v1/me', p10mH($pastor, 'web', ['X-App-Client' => 'web', 'X-App-Version' => '0.1.0']))->assertOk();
    $this->getJson('/api/v1/me', p10mH($pastor, 'android', ['X-App-Client' => 'android', 'X-App-Version' => 'garbage']))->assertOk();
    // The update screen still reads /config.
    $this->getJson('/api/v1/config', ['X-App-Client' => 'android', 'X-App-Version' => '1.0.0'])->assertOk()
        ->assertJsonPath('app.min_version.android', '1.4.0');
});

it('ends a phone session after session.phone_idle_days without use, and keeps it while used (L279.5)', function () {
    /** @var TestCase $this */
    $pastor = $this->makeUser('district_pastor', $this->district('Bunga Central'));
    $headers = p10mH($pastor, 'android');
    $this->travel(13)->days();
    Auth::forgetGuards();
    $this->getJson('/api/v1/me', $headers)->assertOk();
    // 28 days from sign-in, within the 30-day end, but 15 days without use.
    $this->travel(15)->days();
    Auth::forgetGuards();
    $this->getJson('/api/v1/me', $headers)->assertUnauthorized()->assertJsonPath('error.code', 'session_expired')
        ->assertJsonPath('error.details.reason', 'idle');
    // The IT admin's setting applies at once.
    $this->travelBack();
    $short = p10mH($pastor, 'android');
    $admin = $this->makeUser('it_admin');
    Auth::forgetGuards();
    $this->putJson('/api/v1/admin/settings', ['values' => ['session.phone_idle_days' => 2]], p10mH($admin))->assertOk();
    $this->travel(3)->days();
    Auth::forgetGuards();
    $this->getJson('/api/v1/me', $short)->assertUnauthorized()->assertJsonPath('error.details.reason', 'idle');
});
