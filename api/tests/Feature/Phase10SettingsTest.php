<?php

use App\Services\Owner\PlatformInfo;
use App\Support\Settings\Registry;
use App\Support\Settings\Settings;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

require_once __DIR__.'/Phase10Helpers.php';

/*
 * The settings of phase 10 (L278, L279.5): the system settings are the portal's, kept once for the
 * deployment and never listed or changed in the IT admin's settings; the store links are both's;
 * the phone idle limit and the app lock are the IT admin's. The environment template and the
 * platform page list the same keys.
 */

function p10sH(): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders(test()->makeUser('it_admin'));
}

it('keeps the portal\'s settings out of the IT admin\'s settings, and refuses them there (L278)', function () {
    /** @var TestCase $this */
    $headers = p10sH();
    $keys = collect($this->getJson('/api/v1/admin/settings', $headers)->assertOk()->json('groups'))->flatMap(fn ($g) => collect($g['items'])->pluck('key'))->all();
    foreach (Registry::portalKeys() as $key) {
        expect($keys)->not->toContain($key);
    }
    expect($keys)->toContain('session.phone_idle_days', 'security.app_lock_minutes', 'app.store_url.android', 'app.store_url.ios');

    Auth::forgetGuards();
    $this->putJson('/api/v1/admin/settings', ['values' => ['portal.ip_allowlist' => ['10.0.0.0/8']]], $headers)->assertStatus(422)
        ->assertJsonPath('error.details.0.field', 'values.portal.ip_allowlist')
        ->assertJsonPath('error.details.0.message', 'This setting is changed in the owner portal.');
    expect(Settings::instance()->system('portal.ip_allowlist'))->toBe([]);

    Auth::forgetGuards();
    $this->putJson('/api/v1/admin/settings', ['values' => ['app.store_url.ios' => 'https://apps.apple.com/app/id123', 'session.phone_idle_days' => 7,
        'security.app_lock_minutes' => 10]], $headers)->assertOk();
    expect(Settings::instance()->system('app.store_url.ios'))->toBe('https://apps.apple.com/app/id123');
    Auth::forgetGuards();
    $this->getJson('/api/v1/config')->assertOk()->assertJsonPath('app.store_url.ios', 'https://apps.apple.com/app/id123');
    Auth::forgetGuards();
    $this->putJson('/api/v1/admin/settings', ['values' => ['session.phone_idle_days' => 0]], $headers)->assertStatus(422);
    Auth::forgetGuards();
    $this->putJson('/api/v1/admin/settings', ['values' => ['security.app_lock_minutes' => 61]], $headers)->assertStatus(422);
});

it('lists the portal settings of the contract, each with its editor (L278)', function () {
    expect(Registry::portalKeys())->toEqualCanonicalizing([
        'portal.ip_allowlist', 'portal.sentry_url', 'portal.uptime_url', 'health.slow_query_ms', 'alerts.error_spike_count', 'alerts.error_spike_pct',
        'alerts.disk_used_pct', 'alerts.disk_quota_mb', 'security.scan.account_failures', 'security.scan.ip_accounts', 'security.scan.second_step_locks',
        'security.scan.privileged_new_devices', 'security.scan.giving_churches', 'security.scan.reset_pair_hours', 'app.min_version.android', 'app.min_version.ios', 'privacy.breach_steps',
    ]);
    expect(Registry::get('app.store_url.android')['editor'])->toBe(Registry::EDITOR_BOTH)
        ->and(Registry::get('session.phone_idle_days')['editor'])->toBe(Registry::EDITOR_ADMIN)
        ->and(Registry::get('session.phone_idle_days')['default'])->toBe(14)
        ->and(Registry::get('security.app_lock_minutes')['default'])->toBe(5)
        ->and(Registry::get('privacy.breach_steps')['default'])->toBe(Registry::BREACH_STEPS);
    // Every portal page label exists.
    foreach ([...Registry::portalKeys(), 'app.store_url.android', 'app.store_url.ios'] as $key) {
        expect(__('owner.settings.keys.'.$key))->not->toBe('owner.settings.keys.'.$key);
    }
});

it('names on the platform page every key of the production environment template, and only those (L272.3)', function () {
    $template = (string) file_get_contents(base_path('../deploy/.env.production.example'));
    preg_match_all('/^([A-Z][A-Z0-9_]*)=/m', $template, $matches);
    expect(PlatformInfo::TEMPLATE_KEYS)->toEqualCanonicalizing(array_values(array_unique($matches[1])));
    expect($template)->toMatch('/^LOG_STACK=daily\r?$/m');
});
