<?php

use App\Http\Controllers\Api\V1\Admin\AuditLogController;
use App\Models\AuditLog;
use App\Models\Church;
use App\Models\Conference;
use App\Models\Department;
use App\Models\Form;
use App\Models\Giver;
use App\Models\Intervention;
use App\Models\Submission;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\BackupService;
use App\Support\CurrentConference;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/*
 * The no-content rule (L241–L244, G2, G5): the IT admin reads no report content outside an
 * audited intervention. The route sweep (L244.1) calls every GET route of the API as the IT admin
 * with a sent report holding a sentinel member name and amount, and finds neither in any answer
 * or file; a support issue naming them shows only on the support log's own routes (L253). The audit log is scoped, filtered, exported (audited) and hides report notes from
 * readers who do not receive the report (L243, L256.14).
 */

function p9nH(User $user): array
{
    Auth::forgetGuards();

    return test()->tokenHeaders($user);
}

/** The text of an answer, a file's included: an Excel file's XML, a PDF's streams inflated. */
function p9nBody(TestResponse $response): string
{
    $base = $response->baseResponse;
    $body = match (true) {
        $base instanceof BinaryFileResponse => (string) file_get_contents($base->getFile()->getPathname()),
        $base instanceof StreamedResponse => (string) $response->streamedContent(),
        default => (string) $response->getContent(),
    };
    if (str_starts_with($body, 'PK')) {
        $path = tempnam(sys_get_temp_dir(), 'p9n');
        file_put_contents($path, $body);
        $zip = new ZipArchive;
        if ($zip->open($path) === true) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $body .= "\n".$zip->getFromIndex($i);
            }
            $zip->close();
        }
        @unlink($path);
    }
    if (str_starts_with($body, '%PDF')) {
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $body, $streams);
        foreach ($streams[1] as $stream) {
            $body .= "\n".(@gzuncompress($stream) ?: '');
        }
    }

    return $body;
}

/** Every way the sentinels could be written. */
function p9nLeaks(string $body): array
{
    $needles = [SENTINEL_MEMBER, 'Quillfeather', (string) SENTINEL_AMOUNT, number_format(SENTINEL_AMOUNT), number_format(SENTINEL_AMOUNT, 0, '.', ' ')];

    return array_values(array_filter($needles, fn (string $n) => str_contains($body, $n)));
}

it('sweeps every GET route as the IT admin and finds neither sentinel in any answer or file (L244.1)', function () {
    /** @var TestCase $this */
    $district = $this->district('Bunga Central');
    $pastor = $this->makeUser('district_pastor', $district);
    $officer = $this->makeUser('executive_secretary');
    $admin = $this->makeUser('it_admin');
    $owner = $this->makeUser('system_owner');
    $sentinel = sentinelReport($district);
    $returned = sentinelReport($this->district('Makerere'), 'SENTINEL-2');
    $returned->update(['status' => 'returned']);
    $conferenceId = $this->cuc()->id;

    // The free text of report actions carries the sentinels too: the audit log hides it (L243.3).
    AuditLogger::record('submission.return', $conferenceId, $officer->id, 'submission', $returned->id, [
        'reference_no' => $returned->reference_no, 'note' => 'Check the entry for '.SENTINEL_MEMBER,
    ]);
    AuditLogger::record('submission.edit', $conferenceId, $pastor->id, 'submission', $sentinel->id, [
        'reference_no' => $sentinel->reference_no, 'reason' => 'Amount should be '.SENTINEL_AMOUNT, 'paths' => ['gv.amount'],
    ]);
    // A pending intervention gives the IT admin nothing yet (D62).
    $intervention = app(CurrentConference::class)->within($conferenceId, fn () => Intervention::query()->create([
        'conference_id' => $conferenceId, 'submission_id' => $sentinel->id, 'requested_by' => $admin->id,
        'requester_kind' => 'it_admin', 'reason' => 'Totals look wrong', 'status' => 'pending',
    ]));
    // L253: a support issue is free text the IT admin writes; here it names the sentinels, escalated
    // and resolved. Only the support log's own routes show it; no other answer or file does.
    $headers = p9nH($admin);
    $issue = $this->postJson('/api/v1/admin/support-issues', [
        'title' => 'Call about '.SENTINEL_MEMBER, 'category' => 'submission', 'description' => SENTINEL_MEMBER.' gave '.SENTINEL_AMOUNT,
        'reporter_name' => SENTINEL_MEMBER, 'reference_no' => 'Quillfeather '.SENTINEL_AMOUNT,
    ], $headers)->assertCreated()->json('issue.id');
    $this->putJson("/api/v1/admin/support-issues/{$issue}", ['status' => 'escalated'], $headers)->assertOk();
    $this->putJson("/api/v1/admin/support-issues/{$issue}", ['status' => 'resolved', 'resolution' => 'Fixed '.number_format(SENTINEL_AMOUNT)], $headers)->assertOk();
    // The newest backup holds the sentinel report and the issue, sealed (L242).
    $backup = app(BackupService::class)->run($owner, 'manual');
    expect($backup->status)->toBe('succeeded');

    $form = Form::withoutGlobalScope('conference')->findOrFail($sentinel->form_id);
    $church = DB::table('churches')->where('district_id', $district->id)->whereNull('deleted_at')->value('id')
        ?? app(CurrentConference::class)->within($conferenceId, fn () => Church::query()->create(['district_id' => $district->id, 'name' => 'P9N Sentinel Church', 'type' => 'organised'])->id);
    // L340.3: a giver of the sentinel church named with the sentinel name, so the givers routes
    // (phase 11, L303) are swept too and never show the name to the IT admin.
    $giver = app(CurrentConference::class)->within($conferenceId, fn () => Giver::query()->create([
        'conference_id' => $conferenceId, 'church_id' => $church, 'name' => SENTINEL_MEMBER, 'name_normalised' => Giver::normalise(SENTINEL_MEMBER),
        'gender' => 'M', 'notice_version' => 1, 'informed_at' => now(), 'added_by' => $pastor->id,
    ]));
    $department = Department::withoutGlobalScope('conference')->where('conference_id', $conferenceId)->value('id');
    $values = [
        'announcement' => [999999], 'attachment' => [999999], 'backup' => [$backup->id], 'church' => [$church],
        'department' => [$department], 'district' => [$district->id], 'file' => [1], 'id' => [$district->id],
        'format' => ['pdf', 'xlsx'], 'giver' => [$giver->id], 'kind' => ['zones', 'districts', 'types', 'churches'],
        'intervention' => [$intervention->id], 'issue' => [$issue], 'locale' => ['en'], 'period' => [$sentinel->period_id],
        'submission' => [$sentinel->id, $returned->id], 'token' => ['p9n-no-such-token'],
        'user' => [$pastor->id, $admin->id, $officer->id], 'versionId' => [$sentinel->form_version_id],
    ];

    $uris = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var RoutingRoute $route */
        if (! in_array('GET', $route->methods(), true) || ! str_starts_with($route->uri(), 'api/v1/')) {
            continue;
        }
        $expanded = ['/'.$route->uri()];
        foreach ($route->parameterNames() as $name) {
            $choices = $name === 'form'
                ? [$route->bindingFieldFor('form') === 'key' || str_contains($route->uri(), 'design/') ? $form->key : $form->id]
                : ($values[$name] ?? throw new RuntimeException("The sweep has no value for {{$name}} in {$route->uri()}: add one."));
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
    // The same routes with the filters that would find the sentinel report if anything leaked.
    array_push($uris,
        '/api/v1/admin/audit-logs?per_page=200', '/api/v1/admin/audit-logs?category=reports&per_page=200',
        '/api/v1/admin/audit-logs/export.xlsx?category=reports', '/api/v1/admin/report-index?reference=SENTINEL',
        '/api/v1/search?q=Quillfeather', '/api/v1/search?q=SENTINEL', '/api/v1/submissions?form=sabbath_school_q',
        '/api/v1/admin/users?search=a', "/api/v1/submissions/{$sentinel->id}/paper?names=1",
        '/api/v1/admin/security/events?per_page=200', '/api/v1/admin/security/summary?days=90',
        '/api/v1/admin/support-issues?search=Quillfeather',
        "/api/v1/churches/{$church}/givers?q=Quillfeather", "/api/v1/churches/{$church}/givers?include_merged=1",
    );
    // L340.8: the register (#19) and the analysis (#20) with what they need, so their D2 check answers, not validation.
    $treasury = [];
    foreach (['', '.pdf', '.xlsx'] as $file) {
        $treasury[] = "/api/v1/treasury/register{$file}?church={$church}&period={$sentinel->period_id}";
        $treasury[] = "/api/v1/treasury/analysis{$file}?district={$district->id}&year=2026";
    }
    array_push($uris, ...$treasury);
    // The support log's own routes, which show the issue's text to its writer (L253).
    $supportLog = ['/api/v1/admin/support-issues', "/api/v1/admin/support-issues/{$issue}", '/api/v1/admin/support-issues?search=Quillfeather'];

    // Phase 10's /health answers 503 until the scheduler has ticked in the last 10 minutes (L276.2):
    // the sweep runs on a system whose scheduler runs, so every route answers as it does in use.
    DB::table('scheduled_task_runs')->insert(['command' => 'p9n:tick', 'last_started_at' => now()->subMinute(), 'last_finished_at' => now()->subMinute(),
        'last_result' => 'success', 'created_at' => now(), 'updated_at' => now()]);
    // Phase 11 adds files under `throttle:compiled-files` (10 a minute): without this, the sweep's
    // later files answer 429 and are never checked. The rate limits are tested where they are set.
    $this->withoutMiddleware(ThrottleRequests::class);

    $statuses = [];
    foreach (array_unique($uris) as $uri) {
        Auth::forgetGuards();
        $response = $this->withHeaders($headers)->get($uri);
        $statuses[$uri] = $response->getStatusCode();
        expect($response->getStatusCode())->toBeLessThan(500, "GET {$uri} failed: ".mb_substr((string) $response->getContent(), 0, 300));
        if (in_array($uri, $supportLog, true)) {
            expect($response->getStatusCode())->toBe(200, "GET {$uri}")
                ->and(p9nLeaks(p9nBody($response)))->toContain(SENTINEL_MEMBER, (string) SENTINEL_AMOUNT, number_format(SENTINEL_AMOUNT));

            continue;
        }
        expect(p9nLeaks(p9nBody($response)))->toBe([], "GET {$uri} ({$response->getStatusCode()}) shows a sentinel");
    }
    expect(array_diff($supportLog, array_keys($statuses)))->toBe([])
        // Every route was answered, none turned away by a rate limit before it was checked.
        ->and(array_keys(array_filter($statuses, fn (int $status) => $status === 429)))->toBe([]);

    // The sweep reached what matters (L244.1): the backup file, the audit log and its file, the overview.
    foreach (["/api/v1/backups/{$backup->id}/download", '/api/v1/admin/audit-logs?per_page=200', '/api/v1/admin/audit-logs/export.xlsx?category=reports',
        '/api/v1/admin/overview', '/api/v1/admin/report-index?reference=SENTINEL', '/api/v1/interventions', "/api/v1/backups/{$backup->id}",
        // Part 7 (L251–L253): the security page, the roles, the system status and releases.
        '/api/v1/admin/security/summary', '/api/v1/admin/security/events', '/api/v1/admin/security/events?per_page=200', '/api/v1/admin/roles',
        '/api/v1/admin/system/status', '/api/v1/admin/system/releases',
        // Phase 10's probe and phase 11's rights requests as the IT admin logged them (L303.6).
        '/api/v1/health', '/api/v1/admin/giver-rights-requests'] as $uri) {
        expect($statuses[$uri] ?? null)->toBe(200, "GET {$uri}");
    }
    // ... and the report itself stays closed.
    foreach (["/api/v1/submissions/{$sentinel->id}", "/api/v1/submissions/{$sentinel->id}/paper", "/api/v1/submissions/{$sentinel->id}/pdf",
        "/api/v1/submissions/{$sentinel->id}/xlsx", "/api/v1/interventions/{$intervention->id}/report",
        // ... and so does the sentinel giver (L340.3): the givers list, the record and the search.
        "/api/v1/givers/{$giver->id}", "/api/v1/churches/{$church}/givers", "/api/v1/churches/{$church}/givers?q=Quillfeather"] as $uri) {
        expect($statuses[$uri])->toBeGreaterThanOrEqual(400, "GET {$uri}");
    }
    // ... and the register and the analysis refuse the IT admin at their D2 check (L340.8).
    foreach ($treasury as $uri) {
        expect($statuses[$uri] ?? null)->toBe(403, "GET {$uri}");
    }
    expect(count($statuses))->toBeGreaterThan(90);
});

it('scopes the audit log to the conference; a system owner sees every conference or one (L243.1)', function () {
    /** @var TestCase $this */
    $admin = $this->makeUser('it_admin');
    $owner = $this->makeUser('system_owner');
    $other = Conference::query()->create(['name' => 'Other Conference P9N', 'slug' => 'other-p9n']);
    AuditLogger::record('settings.update', $other->id, null, null, null, ['p9n' => 'other']);
    AuditLogger::record('settings.update', $this->cuc()->id, null, null, null, ['p9n' => 'home']);

    $mine = collect($this->getJson('/api/v1/admin/audit-logs?action=settings.&per_page=200', p9nH($admin))->assertOk()->json('data'));
    expect($mine->pluck('meta.p9n')->filter()->values()->all())->toBe(['home']);
    $this->getJson("/api/v1/admin/audit-logs?conference_id={$other->id}", p9nH($admin))->assertForbidden();

    $all = collect($this->getJson('/api/v1/admin/audit-logs?action=settings.&per_page=200', p9nH($owner))->assertOk()->json('data'));
    expect($all->pluck('meta.p9n')->filter()->sort()->values()->all())->toBe(['home', 'other']);
    $one = collect($this->getJson("/api/v1/admin/audit-logs?action=settings.&conference_id={$other->id}", p9nH($owner))->assertOk()->json('data'));
    expect($one->pluck('meta.p9n')->filter()->values()->all())->toBe(['other']);
});

it('answers the new row shape and filters by person, category, subject, IP and dates, with the action matched literally (L243.1, G5)', function () {
    /** @var TestCase $this */
    $admin = $this->makeUser('it_admin');
    $pastor = $this->makeUser('district_pastor', $this->district('Bunga Central'));
    $cuc = $this->cuc()->id;
    AuditLogger::record('auth.login', $cuc, $pastor->id, 'user', $pastor->id, ['client' => 'web']);
    AuditLogger::record('role.grant', $cuc, $admin->id, 'user', $pastor->id, ['role' => 'zone_leader', 'via' => 'admin']);
    AuditLogger::record('giving.view', $cuc, $pastor->id, 'submission', 4242, []);
    AuditLogger::record('announcement.create', $cuc, $admin->id, 'announcement', 7, []);
    AuditLog::query()->where('action', 'announcement.create')->latest('id')->first()->forceFill(['ip' => '10.9.8.7'])->save();

    $row = $this->getJson("/api/v1/admin/audit-logs?user_id={$pastor->id}&action=auth.login", p9nH($admin))->assertOk()->json('data.0');
    expect(array_keys($row))->toBe(['id', 'at', 'action', 'category', 'user', 'subject', 'ip', 'user_agent', 'meta', 'redacted'])
        ->and($row['category'])->toBe('sign_in')->and($row['user'])->toBe(['id' => $pastor->id, 'name' => $pastor->name])
        ->and($row['subject'])->toBe(['type' => 'user', 'id' => (string) $pastor->id])->and($row['redacted'])->toBe([]);
    $meta = $this->getJson('/api/v1/admin/audit-logs?per_page=2', p9nH($admin))->assertOk()->json('meta');
    expect(array_keys($meta))->toBe(['current_page', 'last_page', 'per_page', 'total'])->and($meta['per_page'])->toBe(2);
    $this->getJson('/api/v1/admin/audit-logs?per_page=201', p9nH($admin))->assertUnprocessable();

    $actions = fn (string $query) => collect($this->getJson('/api/v1/admin/audit-logs?per_page=200&'.$query, p9nH($admin))->assertOk()->json('data'))
        ->pluck('action')->unique()->values()->all();
    expect($actions('category=roles'))->toBe(['role.grant'])
        ->and($actions('category=giving_views'))->toBe(['giving.view'])
        ->and($actions('category=other'))->not->toContain('auth.login', 'role.grant', 'giving.view')
        ->and($actions('category=other'))->toContain('announcement.create')
        ->and($actions('subject_type=submission&subject_id=4242'))->toBe(['giving.view'])
        ->and($actions('ip=10.9.8.7'))->toBe(['announcement.create'])
        // `_` and `%` are literal: "auth_login" and "%" match nothing.
        ->and($actions('action=auth_login'))->toBe([])
        ->and($actions('action=%25'))->toBe([])
        ->and($actions('from=2000-01-01&to=2000-01-02'))->toBe([]);
    $today = now()->toDateString();
    expect($actions("from={$today}&to={$today}&category=sign_in"))->toContain('auth.login');
    $this->getJson('/api/v1/admin/audit-logs?category=nope', p9nH($admin))->assertUnprocessable();

    $menu = $this->getJson('/api/v1/admin/audit-logs/actions', p9nH($admin))->assertOk()->json();
    expect($menu['categories'])->toBe(['sign_in', 'accounts', 'roles', 'configuration', 'forms', 'reports', 'giving_views', 'interventions', 'backups', 'other'])
        ->and(collect($menu['actions'])->firstWhere('action', 'role.grant'))->toBe(['action' => 'role.grant', 'category' => 'roles']);

    $pastorHeaders = p9nH($pastor);
    $this->getJson('/api/v1/admin/audit-logs', $pastorHeaders)->assertForbidden();
    $this->getJson('/api/v1/admin/audit-logs/actions', $pastorHeaders)->assertForbidden();
    $this->getJson('/api/v1/admin/audit-logs/export.xlsx', $pastorHeaders)->assertForbidden();
});

it('hides report notes from readers who do not receive the report, and shows them to one who does (L243.3, L256.14)', function () {
    /** @var TestCase $this */
    $district = $this->district('Bunga Central');
    $admin = $this->makeUser('it_admin');
    $officer = $this->makeUser('executive_secretary');
    $submission = sentinelReport($district, 'SENTINEL-R');
    $cuc = $this->cuc()->id;
    AuditLogger::record('submission.return', $cuc, $officer->id, 'submission', $submission->id, ['reference_no' => 'SENTINEL-R', 'note' => 'Fix '.SENTINEL_MEMBER]);
    AuditLogger::record('edit_request.create', $cuc, $officer->id, 'edit_request', 77, ['submission_id' => $submission->id, 'reason' => 'Typo']);
    AuditLogger::record('submission.receive', $cuc, $officer->id, 'submission', $submission->id, ['note' => 'not a redacted action']);

    $rows = collect($this->getJson('/api/v1/admin/audit-logs?category=reports&per_page=200', p9nH($admin))->assertOk()->json('data'));
    $return = $rows->firstWhere('action', 'submission.return');
    expect($return['meta'])->toBe(['reference_no' => 'SENTINEL-R', 'note' => null])->and($return['redacted'])->toBe(['note'])
        ->and($rows->firstWhere('action', 'edit_request.create')['meta']['reason'])->toBeNull()
        ->and($rows->firstWhere('action', 'edit_request.create')['redacted'])->toBe(['reason'])
        ->and($rows->firstWhere('action', 'submission.receive')['redacted'])->toBe([]);

    // A reader who can open the report sees the note (here an officer given audit.view for the test).
    app(PermissionRegistrar::class)->setPermissionsTeamId($cuc);
    $officer->givePermissionTo('audit.view');
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    $seen = collect($this->getJson('/api/v1/admin/audit-logs?category=reports&per_page=200', p9nH($officer->fresh()))->assertOk()->json('data'));
    expect($seen->firstWhere('action', 'submission.return')['meta']['note'])->toBe('Fix '.SENTINEL_MEMBER)
        ->and($seen->firstWhere('action', 'submission.return')['redacted'])->toBe([]);

    // The redaction helper is the one the export uses.
    $entry = AuditLog::query()->where('action', 'submission.return')->latest('id')->first();
    expect(AuditLogController::redact($entry, [])[1])->toBe(['note']);
});

it('exports the audit log to Excel with the same filters and redaction, audited; more than 10,000 rows is refused (L243.1)', function () {
    /** @var TestCase $this */
    $district = $this->district('Bunga Central');
    $admin = $this->makeUser('it_admin');
    $submission = sentinelReport($district, 'SENTINEL-X');
    AuditLogger::record('submission.return', $this->cuc()->id, $admin->id, 'submission', $submission->id, ['reference_no' => 'SENTINEL-X', 'note' => SENTINEL_MEMBER]);

    $response = $this->get('/api/v1/admin/audit-logs/export.xlsx?category=reports', p9nH($admin))->assertOk();
    $text = p9nBody($response);
    expect($text)->toContain('submission.return')->and($text)->toContain('SENTINEL-X')->and($text)->toContain('(hidden: note)')
        ->and(p9nLeaks($text))->toBe([]);
    $audit = AuditLog::query()->where('action', 'audit.export')->latest('id')->first();
    expect($audit->user_id)->toBe($admin->id)->and($audit->meta['filters'])->toBe(['category' => 'reports'])
        ->and($audit->meta['rows'])->toBeGreaterThan(0);

    $now = now();
    foreach (array_chunk(range(1, AuditLogController::EXPORT_MAX + 1), 1000) as $chunk) {
        DB::table('audit_logs')->insert(array_map(fn () => [
            'conference_id' => $this->cuc()->id, 'action' => 'p9n.bulk', 'meta' => '{}', 'created_at' => $now,
        ], $chunk));
    }
    $this->getJson('/api/v1/admin/audit-logs/export.xlsx?action=p9n.bulk', p9nH($admin))
        ->assertUnprocessable()->assertJsonPath('error.code', 'export_too_large')
        ->assertJsonPath('error.details.max', AuditLogController::EXPORT_MAX)
        ->assertJsonPath('error.details.total', AuditLogController::EXPORT_MAX + 1);
});

it('audits every PDF and Excel file of a report (submission.export, L243.2)', function () {
    /** @var TestCase $this */
    $district = $this->district('Bunga Central');
    $pastor = $this->makeUser('district_pastor', $district);
    $submission = Submission::withoutGlobalScope('conference')->findOrFail(sentinelReport($district, 'SENTINEL-E')->id);

    $this->get("/api/v1/submissions/{$submission->id}/pdf", p9nH($pastor))->assertOk();
    $this->get("/api/v1/submissions/{$submission->id}/xlsx", p9nH($pastor))->assertOk();

    $entries = AuditLog::query()->where('action', 'submission.export')->where('subject_id', (string) $submission->id)->orderBy('id')->get();
    expect($entries->pluck('meta')->all())->toBe([
        ['format' => 'pdf', 'reference_no' => 'SENTINEL-E'], ['format' => 'xlsx', 'reference_no' => 'SENTINEL-E'],
    ])->and($entries->pluck('user_id')->unique()->all())->toBe([$pastor->id]);
});

it('matches the report index reference literally (G5)', function () {
    /** @var TestCase $this */
    $admin = $this->makeUser('it_admin');
    sentinelReport($this->district('Bunga Central'), 'SENTINEL-L');

    expect($this->getJson('/api/v1/admin/report-index?reference=SENTINEL-L', p9nH($admin))->assertOk()->json('data'))->toHaveCount(1)
        ->and($this->getJson('/api/v1/admin/report-index?reference=SENTINEL_L', p9nH($admin))->assertOk()->json('data'))->toBe([])
        ->and($this->getJson('/api/v1/admin/report-index?reference=%25', p9nH($admin))->assertOk()->json('data'))->toBe([]);
});
