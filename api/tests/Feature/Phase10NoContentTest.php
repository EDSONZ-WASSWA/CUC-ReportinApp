<?php

use App\Models\Incident;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\BackupService;
use App\Support\Observability\RequestLines;
use App\Support\Owner\OwnerHost;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

require_once __DIR__.'/Phase10Helpers.php';

/*
 * The portal's no-content rule (D2, L277), the twin of Phase9NoContentTest: every GET page of the
 * owner host, with a sent report naming a sentinel member and amount, its giving viewed, its free
 * text in the audit log, a failed job and request lines about it, shows neither sentinel.
 */

function p10nBody(TestResponse $response): string
{
    $base = $response->baseResponse;

    return $base instanceof StreamedResponse ? (string) $response->streamedContent() : (string) $response->getContent();
}

function p10nLeaks(string $body): array
{
    $needles = [SENTINEL_MEMBER, 'Quillfeather', (string) SENTINEL_AMOUNT, number_format(SENTINEL_AMOUNT), number_format(SENTINEL_AMOUNT, 0, '.', ' ')];

    return array_values(array_filter($needles, fn (string $n) => str_contains($body, $n)));
}

it('sweeps every GET page of the owner portal as a system owner and finds neither sentinel (L277)', function () {
    /** @var TestCase $this */
    File::ensureDirectoryExists(RequestLines::directory());
    File::cleanDirectory(RequestLines::directory());
    config(['cuc.observability.request_lines' => true]);

    $district = $this->district('Bunga Central');
    $pastor = $this->makeUser('district_pastor', $district);
    $officer = $this->makeUser('executive_treasurer');
    $admin = $this->makeUser('it_admin');
    $owner = p10Owner();
    $sentinel = sentinelReport($district);
    $cuc = $this->cuc()->id;

    // The report's free text and its giving view are in the audit log; the giving itself never is.
    AuditLogger::record('submission.return', $cuc, $officer->id, 'submission', $sentinel->id, ['reference_no' => $sentinel->reference_no,
        'note' => 'Check the entry for '.SENTINEL_MEMBER]);
    AuditLogger::record('submission.edit', $cuc, $pastor->id, 'submission', $sentinel->id, ['reference_no' => $sentinel->reference_no,
        'reason' => 'Amount should be '.SENTINEL_AMOUNT, 'paths' => ['gv.amount']]);
    AuditLogger::record('giving.view', $cuc, $officer->id, 'submission', $sentinel->id, ['church_id' => null, 'district_id' => $district->id]);
    // The app's own reads of the report write request lines; a failed job carried the giving.
    Auth::forgetGuards();
    $this->getJson("/api/v1/submissions/{$sentinel->id}?q=".urlencode(SENTINEL_MEMBER), $this->tokenHeaders($pastor))->assertOk();
    $uuid = (string) Str::uuid();
    DB::table('failed_jobs')->insert(['uuid' => $uuid, 'connection' => 'database', 'queue' => 'default',
        'payload' => json_encode(['uuid' => $uuid, 'displayName' => 'App\\Jobs\\SendReceipt', 'data' => ['commandName' => 'App\\Jobs\\SendReceipt',
            'command' => serialize((object) ['note' => SENTINEL_MEMBER.' '.SENTINEL_AMOUNT])]]),
        'exception' => 'RuntimeException: receipt for '.SENTINEL_AMOUNT." failed\n#0 {main}", 'failed_at' => now()]);
    // L283.1, L284.3: error lines that name the member in quotes and without them, with a 5-digit amount, and a
    // database error with its bound values.
    $quoted = (string) Str::uuid();
    $sql = (string) Str::uuid();
    $plain = (string) Str::uuid();
    foreach ([$plain => 'RuntimeException: Mail to member '.SENTINEL_MEMBER." failed for 73409\n#0 {main}", $quoted => "RuntimeException: Mail to member '".SENTINEL_MEMBER."' failed for 73409 in D:\\app\\Jobs\\SendReceipt.php:12\n#0 {main}",
        $sql => "Illuminate\\Database\\QueryException: SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '".SENTINEL_MEMBER
            ."' for key 'x' (Connection: mysql, SQL: insert into givers values ('".SENTINEL_MEMBER."', 73409))\n#0 {main}"] as $id => $exception) {
        DB::table('failed_jobs')->insert(['uuid' => $id, 'connection' => 'database', 'queue' => 'default',
            'payload' => json_encode(['uuid' => $id, 'displayName' => 'App\\Jobs\\SendReceipt']), 'exception' => $exception, 'failed_at' => now()]);
    }
    $backup = app(BackupService::class)->run($owner, 'manual');
    p10SignIn($owner);
    p10Post('/incidents', ['found_at' => '2026-11-15T08:30', 'categories' => ['giving'], 'summary' => 'Phone lost']);
    $incident = Incident::query()->sole();

    $privileged = User::query()->whereIn('id', [$officer->id, $admin->id, $owner->id])->pluck('id')->all();
    $values = [
        'incident' => [$incident->id], 'backup' => [$backup->id], 'user' => [$pastor->id, $officer->id, $admin->id], 'uuid' => [$uuid, $quoted, $sql, $plain],
        'account' => $privileged, 'action' => ['reset-password', 'suspend', 'post', 'email', 'reset-second-step'],
    ];
    $uris = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var RoutingRoute $route */
        if (! in_array('GET', $route->methods(), true) || $route->getDomain() !== OwnerHost::host()) {
            continue;
        }
        $expanded = ['/'.ltrim($route->uri(), '/')];
        foreach ($route->parameterNames() as $name) {
            $choices = $values[$name] ?? throw new RuntimeException("The sweep has no value for {{$name}} in {$route->uri()}: add one.");
            $next = [];
            foreach ($expanded as $uri) {
                foreach ($choices as $choice) {
                    $next[] = preg_replace('/\{'.$name.'(:[^}]+)?\??\}/', (string) $choice, $uri);
                }
            }
            $expanded = $next;
        }
        array_push($uris, ...$expanded);
    }
    array_push($uris, '/?range=hour', '/?range=month', '/logs?q=Quillfeather', '/requests?status=sample', '/requests?route=api/v1/submissions/{submission}',
        '/audit?category=reports', '/audit?subject_type=submission&subject_id='.$sentinel->id, '/audit?preset=giving_views',
        '/users?q=Quillfeather', '/users?q='.urlencode((string) $pastor->email), "/jobs/{$uuid}/confirm?action=forget", '/security?state=reviewed',
        // L340.6: the retention confirm pages.
        "/retention/confirm?conference_id={$cuc}&action=confirm", "/retention/confirm?conference_id={$cuc}&action=withdraw");
    // L340.7: no page is turned away by a rate limit before it is checked.
    $this->withoutMiddleware(ThrottleRequests::class);

    $statuses = [];
    foreach (array_unique($uris) as $uri) {
        $response = p10Get($uri);
        $statuses[$uri] = $response->getStatusCode();
        expect($response->getStatusCode())->toBeLessThan(500, "GET {$uri} failed: ".mb_substr((string) $response->getContent(), 0, 300));
        if (str_ends_with($uri, '/download')) {
            continue; // the sealed backup: ciphertext (Phase9NoContentTest opens nothing in it either)
        }
        $body = p10nBody($response);
        // A search page shows back what was typed in its box: the owner's own query, not what it found.
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
        if (is_string($query['q'] ?? null)) {
            $body = str_replace('value="'.e($query['q']).'"', 'value=""', $body);
        }
        expect(p10nLeaks($body))->toBe([], "GET {$uri} ({$response->getStatusCode()}) shows a sentinel");
    }
    expect(array_keys(array_filter($statuses, fn (int $status) => $status === 429)))->toBe([]);
    foreach (['/', '/logs', '/requests', '/audit', '/audit?category=reports', '/jobs', "/users/{$pastor->id}", "/incidents/{$incident->id}",
        "/backups/{$backup->id}", '/platform', '/settings', '/retention', "/retention/confirm?conference_id={$cuc}&action=confirm", '/alerts', '/app-health', '/app-versions'] as $uri) {
        expect($statuses[$uri] ?? null)->toBe(200, "GET {$uri}");
    }
    expect(count($statuses))->toBeGreaterThan(40);
    // The job pages show neither the member, quoted or not, nor the 5-digit amount, nor any other word of the message (L283.1, L284.3).
    foreach (['/jobs', "/jobs/{$quoted}/confirm?action=retry", "/jobs/{$sql}/confirm?action=forget", "/jobs/{$plain}/confirm?action=retry"] as $uri) {
        $body = p10nBody(p10Get($uri)->assertOk());
        expect(p10nLeaks($body))->toBe([], "GET {$uri}")->and($body)->not->toContain('73409', "GET {$uri}")
            ->and($body)->not->toContain('Mail to member', "GET {$uri}")->and($body)->not->toContain('Okwonga', "GET {$uri}");
    }
});
