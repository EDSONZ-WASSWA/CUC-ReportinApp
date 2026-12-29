<?php

/*
 * Phase 10: helpers shared by the owner portal's tests (required by each Phase10*Test.php file;
 * this file holds no test). The portal answers on OWNER_PORTAL_HOST, `owner.localhost` in
 * phpunit.xml. Every request first forgets the guards, so each one reads the account afresh from
 * the database, as a new request in production does.
 */

use App\Models\AuditLog;
use App\Models\User;
use App\Support\Settings\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;

const P10_HOST = 'http://owner.localhost';

/** A portal address as Laravel writes it in a redirect: the root without a trailing slash. */
function p10Url(string $path): string
{
    return $path === '/' ? P10_HOST : P10_HOST.$path;
}

function p10Get(string $path, array $headers = []): TestResponse
{
    Auth::forgetGuards();

    return p10Back(test()->withHeaders($headers)->get(p10Url($path)));
}

function p10Post(string $path, array $data = [], array $headers = []): TestResponse
{
    Auth::forgetGuards();

    return p10Back(test()->withHeaders($headers)->post(p10Url($path), $data));
}

/**
 * A test's relative URL is made from the last request's host: after a portal request, the app's
 * own requests that follow (`/api/v1/...`) go to APP_URL again, not to the owner host.
 */
function p10Back(TestResponse $response): TestResponse
{
    app()->instance('request', Request::create((string) config('app.url')));

    return $response;
}

/** A system owner with a confirmed authenticator (TestCase::TEST_TOTP_SECRET), password `password`. */
function p10Owner(array $attributes = []): User
{
    $owner = test()->makeUser('system_owner', null, 'district_pastor', $attributes);
    test()->enrolSecondStep($owner);

    return $owner->fresh();
}

/** Signs in to the portal as a person does: the password, then the authenticator code. */
function p10SignIn(User $owner, string $password = 'password'): void
{
    p10Post('/sign-in', ['identifier' => $owner->email, 'password' => $password])->assertRedirect(p10Url('/sign-in/code'));
    p10Post('/sign-in/code', ['code' => test()->totpCode($owner)])->assertRedirect(p10Url('/'));
}

/** The portal's audit entries of an action, oldest first. */
function p10Audits(string $action): array
{
    return AuditLog::query()->where('action', $action)->orderBy('id')->get()
        ->map(fn (AuditLog $a) => ['user_id' => $a->user_id, 'conference_id' => $a->conference_id, 'meta' => $a->meta])->all();
}

/** Writes a system setting as the portal stores it (on the home conference). */
function p10Setting(string $key, mixed $value): void
{
    $settings = Settings::instance();
    $settings->write((int) $settings->homeConferenceId(), $key, $value);
    $settings->forget();
}
