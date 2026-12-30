<?php

use App\Http\Middleware\Owner\OwnerPortalGate;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Settings\Settings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

require_once __DIR__.'/Phase10Helpers.php';

/*
 * The owner portal's door (L266, L267): its own host, its own guard and cookie, the app's password
 * step with its locks, then the authenticator every time; the session's limits; the IP allow-list;
 * the headers; the audit of every page and action.
 */

it('serves the portal on its own host only, never the app\'s API there, and sends anyone not signed in to sign-in (L266)', function () {
    /** @var TestCase $this */
    $this->get('http://localhost/sign-in')->assertNotFound();
    $this->get('http://localhost/owner.css')->assertNotFound();

    p10Get('/')->assertRedirect(p10Url('/sign-in'));
    p10Get('/logs')->assertRedirect(p10Url('/sign-in'));
    $page = p10Get('/sign-in')->assertOk()->assertSee('name="identifier"', false)->assertSee('name="password"', false);
    expect($page->headers->get('Content-Security-Policy'))->toBe(OwnerPortalGate::CSP)
        ->and($page->headers->get('Cache-Control'))->toContain('no-store')
        ->and($page->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($page->headers->get('X-Request-Id'))->toMatch('/^[0-9A-HJKMNP-TV-Z]{12}$/')
        ->and((string) $page->getContent())->not->toContain('<script');

    $api = p10Get('/api/v1/config')->assertNotFound();
    expect($api->headers->get('Content-Type'))->toContain('text/html')
        ->and($api->headers->get('Content-Security-Policy'))->toBe(OwnerPortalGate::CSP);
    p10Get('/no-such-page')->assertNotFound()->assertSee(__('owner.errors.404'));

    $css = p10Get('/owner.css')->assertOk();
    expect($css->headers->get('Content-Type'))->toContain('text/css');
    expect(p10Audits('portal.view'))->toBe([]);
});

it('signs an owner in with the password and then the authenticator, on its own cookie, and audits it (L267.2)', function () {
    /** @var TestCase $this */
    $owner = p10Owner();

    $password = p10Post('/sign-in', ['identifier' => $owner->email, 'password' => 'password'])->assertRedirect(p10Url('/sign-in/code'));
    $cookie = collect($password->headers->getCookies())->first(fn ($c) => $c->getName() === OwnerPortalGate::COOKIE);
    expect($cookie)->not->toBeNull()
        ->and($cookie->isSecure())->toBeTrue()->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('strict')->and($cookie->getDomain())->toBeNull();
    // No API token and no login challenge row: the portal's challenge lives in the session.
    expect($owner->tokens()->count())->toBe(0)->and(DB::table('login_challenges')->count())->toBe(0);
    p10Get('/sign-in/code')->assertOk()->assertSee('name="code"', false);

    p10Post('/sign-in/code', ['code' => $this->totpCode($owner)])->assertRedirect(p10Url('/'));
    p10Get('/')->assertOk()->assertSee(__('owner.nav.health'));

    expect(p10Audits('portal.sign_in'))->toBe([['user_id' => $owner->id, 'conference_id' => null, 'meta' => ['method' => 'totp']]])
        ->and(p10Audits('portal.view'))->toHaveCount(1)
        ->and(p10Audits('portal.view')[0]['meta'])->toBe(['page' => 'health', 'filters' => []])
        ->and(p10Audits('auth.login'))->toBe([])
        ->and($owner->tokens()->count())->toBe(0);

    // A portal session opens nothing in the app's API, and an API token opens nothing here.
    Auth::forgetGuards();
    $this->getJson('http://localhost/api/v1/me')->assertUnauthorized();
    p10Post('/sign-out')->assertRedirect(p10Url('/sign-in'));
    expect(p10Audits('portal.sign_out'))->toHaveCount(1);
    p10Get('/')->assertRedirect(p10Url('/sign-in'));
    $headers = $this->tokenHeaders($owner);
    p10Get('/', $headers)->assertRedirect(p10Url('/sign-in'));
});

it('refuses who is not an owner, an owner without an authenticator and a temporary password, through the app\'s audit (L267.2)', function () {
    /** @var TestCase $this */
    $admin = $this->makeUser('it_admin');
    $this->enrolSecondStep($admin);
    p10Post('/sign-in', ['identifier' => $admin->email, 'password' => 'password'])->assertRedirect(p10Url('/sign-in'))
        ->assertSessionHasErrors(['identifier' => __('owner.sign_in.not_owner')]);

    $unenrolled = $this->makeUser('system_owner');
    p10Post('/sign-in', ['identifier' => $unenrolled->email, 'password' => 'password'])
        ->assertSessionHasErrors(['identifier' => __('owner.sign_in.enrolment_required')]);

    $temporary = p10Owner(['must_change_password' => true, 'password_temporary_until' => now()->addDay()]);
    p10Post('/sign-in', ['identifier' => $temporary->email, 'password' => 'password'])
        ->assertSessionHasErrors(['identifier' => __('owner.sign_in.temporary_password')]);

    $owner = p10Owner();
    p10Post('/sign-in', ['identifier' => $owner->email, 'password' => 'wrong-password1'])
        ->assertSessionHasErrors(['identifier' => __('cuc.errors.invalid_credentials')]);
    p10Get('/sign-in/code')->assertRedirect(p10Url('/sign-in'));

    $failed = collect(p10Audits('auth.login_failed'));
    expect($failed->pluck('meta.reason')->all())->toBe(['not_owner', 'owner_enrolment_required', 'temporary_password', 'invalid_credentials'])
        ->and($failed->pluck('meta.context')->unique()->all())->toBe(['portal'])
        ->and($failed->pluck('user_id')->all())->toBe([$admin->id, $unenrolled->id, $temporary->id, $owner->id])
        ->and(p10Audits('portal.sign_in'))->toBe([]);
});

it('counts wrong codes towards the second-step lock, restarts after five, spends a recovery code and refuses a used step (L267.2)', function () {
    /** @var TestCase $this */
    $owner = p10Owner();
    $this->enrolSecondStep($owner, ['AAAAA-BBBBB', 'CCCCC-DDDDD']);

    p10Post('/sign-in', ['identifier' => $owner->email, 'password' => 'password']);
    foreach ([4, 3, 2, 1] as $left) {
        p10Post('/sign-in/code', ['code' => '000000'])->assertRedirect(p10Url('/sign-in/code'))
            ->assertSessionHasErrors(['code' => __('owner.sign_in.code_invalid', ['left' => $left])]);
    }
    p10Post('/sign-in/code', ['code' => '000000'])->assertRedirect(p10Url('/sign-in'))
        ->assertSessionHasErrors(['identifier' => __('owner.sign_in.challenge_expired')]);
    p10Get('/sign-in/code')->assertRedirect(p10Url('/sign-in'));
    $failed = collect(p10Audits('auth.second_step.failed'));
    expect($failed)->toHaveCount(5)
        ->and($failed->pluck('meta.attempts_left')->all())->toBe([4, 3, 2, 1, 0])
        ->and($failed->pluck('meta.context')->unique()->all())->toBe(['portal']);

    // A recovery code signs in and is spent.
    p10Post('/sign-in', ['identifier' => $owner->email, 'password' => 'password']);
    p10Post('/sign-in/code', ['code' => 'aaaaa-bbbbb'])->assertRedirect(p10Url('/'));
    expect(p10Audits('portal.sign_in')[0]['meta'])->toBe(['method' => 'recovery'])
        ->and(collect(p10Audits('auth.recovery_code.used'))->pluck('meta')->all())->toBe([['remaining' => 1, 'context' => 'portal']]);
    p10Post('/sign-out');
    p10Post('/sign-in', ['identifier' => $owner->email, 'password' => 'password']);
    p10Post('/sign-in/code', ['code' => 'AAAAA-BBBBB'])->assertSessionHasErrors('code');

    // A step used once is refused the second time.
    $code = $this->totpCode($owner);
    p10Post('/sign-in/code', ['code' => $code])->assertRedirect(p10Url('/'));
    p10Post('/sign-out');
    p10Post('/sign-in', ['identifier' => $owner->email, 'password' => 'password']);
    p10Post('/sign-in/code', ['code' => $code])->assertSessionHasErrors('code');
});

it('locks the second step after ten wrong codes across challenges, as the app does (L238.8, L267.2)', function () {
    /** @var TestCase $this */
    $owner = p10Owner();
    foreach ([1, 2] as $round) {
        p10Post('/sign-in', ['identifier' => $owner->email, 'password' => 'password'])->assertRedirect(p10Url('/sign-in/code'));
        foreach (range(1, 5) as $try) {
            p10Post('/sign-in/code', ['code' => '000000']);
        }
    }
    expect(p10Audits('auth.second_step.locked'))->toHaveCount(1)
        ->and(p10Audits('auth.second_step.locked')[0]['meta']['context'])->toBe('portal');
    p10Post('/sign-in', ['identifier' => $owner->email, 'password' => 'password']);
    p10Post('/sign-in/code', ['code' => $this->totpCode($owner)])->assertRedirect(p10Url('/sign-in/code'))->assertSessionHasErrors('code');
    expect(p10Audits('portal.sign_in'))->toBe([]);
});

it('ends a session after 15 idle minutes, after 8 hours however busy, and when the account changes (L267.3)', function () {
    /** @var TestCase $this */
    $owner = p10Owner();
    p10SignIn($owner);
    $this->travel(14)->minutes();
    p10Get('/')->assertOk();
    $this->travel(15)->minutes();
    p10Get('/')->assertRedirect(p10Url('/sign-in'))->assertSessionHas('status', __('owner.sign_in.ended'));
    p10Get('/')->assertRedirect(p10Url('/sign-in'));

    p10SignIn($owner);
    foreach (range(1, 48) as $i) {
        $this->travel(10)->minutes();
        $response = p10Get('/alerts');
    }
    $response->assertRedirect(p10Url('/sign-in'));

    // The password changes elsewhere: the next request ends the session.
    p10SignIn($owner);
    p10Get('/alerts')->assertOk();
    User::query()->whereKey($owner->id)->update(['password' => Hash::make('another-pass1')]);
    p10Get('/alerts')->assertRedirect(p10Url('/sign-in'));

    // So does a suspension, or a second-step reset.
    p10SignIn($owner, 'another-pass1');
    User::query()->whereKey($owner->id)->update(['status' => 'suspended']);
    p10Get('/alerts')->assertRedirect(p10Url('/sign-in'));
    User::query()->whereKey($owner->id)->update(['status' => 'approved']);
    p10SignIn($owner, 'another-pass1');
    User::query()->whereKey($owner->id)->update(['totp_confirmed_at' => null, 'totp_secret' => null]);
    p10Get('/alerts')->assertRedirect(p10Url('/sign-in'));
});

it('lets only the allow-listed addresses in, the sign-in pages too, refuses a list that would shut the owner out and clears it at the console (L267.4)', function () {
    /** @var TestCase $this */
    $owner = p10Owner();
    p10SignIn($owner);

    p10Post('/settings', ['portal__ip_allowlist' => "10.0.0.0/8\n192.168.1.7"])->assertRedirect(p10Url('/settings'))
        ->assertSessionHasErrors(['portal__ip_allowlist' => __('owner.settings.would_lock_out', ['ip' => '127.0.0.1'])]);
    expect(Settings::instance()->system('portal.ip_allowlist'))->toBe([]);
    p10Post('/settings', ['portal__ip_allowlist' => "not an address\n127.0.0.1"])->assertSessionHasErrors('values.portal.ip_allowlist');

    p10Post('/settings', ['portal__ip_allowlist' => "127.0.0.0/8\n10.0.0.0/8"])->assertRedirect(p10Url('/settings'))->assertSessionHasNoErrors();
    expect(Settings::instance()->system('portal.ip_allowlist'))->toBe(['127.0.0.0/8', '10.0.0.0/8']);
    $update = collect(p10Audits('settings.update'))->last();
    expect($update['meta']['key'])->toBe('portal.ip_allowlist')->and($update['user_id'])->toBe($owner->id);
    p10Get('/settings')->assertOk();

    // Another address is refused before the sign-in pages too, with a plain page.
    p10Setting('portal.ip_allowlist', ['10.0.0.0/8']);
    $blocked = p10Get('/sign-in')->assertForbidden()->assertSee(__('owner.errors.blocked'));
    expect($blocked->headers->get('Content-Security-Policy'))->toBe(OwnerPortalGate::CSP);
    p10Get('/')->assertForbidden();
    // The app is not behind the list.
    $this->getJson('http://localhost/api/v1/config')->assertOk();

    expect(Artisan::call('owner:allowlist', ['--clear' => true]))->toBe(0);
    expect(Settings::instance()->system('portal.ip_allowlist'))->toBe([]);
    expect(collect(p10Audits('settings.update'))->last()['meta'])->toMatchArray(['key' => 'portal.ip_allowlist', 'via' => 'console']);
    // The address is let in again, and the session the list held back is still open.
    p10Get('/')->assertOk();
});

it('writes portal.view with the page and its filters, never what it found, and nothing for sign-in or the stylesheet (L267.5)', function () {
    /** @var TestCase $this */
    $owner = p10Owner();
    p10Get('/sign-in');
    p10Get('/owner.css');
    p10SignIn($owner);
    p10Get('/audit?action=auth.&user_id='.$owner->id.'&unknown=1')->assertOk();
    p10Get('/requests?status=5xx&route='.str_repeat('x', 300))->assertOk();

    $views = collect(p10Audits('portal.view'))->pluck('meta')->all();
    expect($views[0])->toBe(['page' => 'audit', 'filters' => ['user_id' => (string) $owner->id, 'action' => 'auth.']])
        ->and($views[1]['page'])->toBe('requests')
        ->and($views[1]['filters']['status'])->toBe('5xx')
        ->and(mb_strlen($views[1]['filters']['route']))->toBe(200);
    expect(collect(p10Audits('portal.view'))->pluck('user_id')->unique()->all())->toBe([$owner->id]);
});

it('records no free text of a search box: its length on /logs, the ids found on /users, other filters as typed (L281)', function () {
    /** @var TestCase $this */
    $owner = p10Owner();
    $pastor = $this->makeUser('district_pastor', $this->district('Bunga Central'));
    p10SignIn($owner);

    p10Get('/logs?level=error&q='.urlencode('  Zebedee Quillfeather  '))->assertOk();
    p10Get('/users?q='.urlencode((string) $pastor->email))->assertOk()->assertSee('/users/'.$pastor->id, false);
    p10Get('/users?q='.urlencode('Zebedee Quillfeather'))->assertOk();
    p10Get('/users?q='.urlencode((string) $pastor->phone))->assertOk();
    p10Get('/users')->assertOk();

    $views = collect(p10Audits('portal.view'))->pluck('meta')->all();
    expect($views)->toBe([
        ['page' => 'logs', 'filters' => ['level' => 'error', 'q_length' => 20]],
        ['page' => 'users', 'filters' => ['found' => [$pastor->id]]],
        ['page' => 'users', 'filters' => ['found' => []]],
        ['page' => 'users', 'filters' => ['found' => [$pastor->id]]],
        ['page' => 'users', 'filters' => []],
    ]);
    $raw = (string) json_encode(AuditLog::query()->where('action', 'portal.view')->pluck('meta')->all());
    expect($raw)->not->toContain('Zebedee')->not->toContain((string) $pastor->email)->not->toContain(ltrim((string) $pastor->phone, '+'));
});
