<?php

use App\Services\Owner\LogReader;
use App\Support\Logging\MaskSensitive;
use App\Support\Logging\SentryScrubber;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\Stacktrace;
use Sentry\UserDataBag;
use Tests\TestCase;

require_once __DIR__.'/Phase10Helpers.php';

/*
 * L269.2, L270.2, L277: nothing that names a person, a figure, a secret or a bound value leaves
 * through a log line, the log viewer or a Sentry event. The shapes are the real ones: a
 * QueryException whose message Laravel fills with the bindings, the PDOException under it, a
 * context with nested answers.
 */

function p10kQueryException(): QueryException
{
    $pdo = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'zebedee@example.org' for key 'users_email_unique'");
    $pdo->errorInfo = ['23000', 1062, "Duplicate entry 'zebedee@example.org' for key 'users_email_unique'"];

    return new QueryException('mysql', 'insert into `users` (`name`, `email`, `phone`, `amount`) values (?, ?, ?, ?)',
        ['Zebedee Quillfeather-Okwonga', 'zebedee@example.org', '+256772123456', '7340921.0000'], $pdo);
}

/** The words that must never appear. */
function p10kLeaks(string $text): array
{
    return array_values(array_filter(['Zebedee', 'Quillfeather', 'zebedee@example.org', '7340921', '+256772123456', '772123456', 's3cret-Pass1', '42|abcdefghijklmnopqrstuvwxyz0123'],
        fn (string $needle) => str_contains($text, $needle)));
}

it('masks a QueryException to its codes and SQL with placeholders, and the PDOException under it to its codes (L269.2)', function () {
    $e = p10kQueryException();
    expect($e->getMessage())->toContain('zebedee@example.org'); // Laravel's own message holds the bindings
    $described = MaskSensitive::exception($e);
    expect($described['class'])->toBe(QueryException::class)
        ->and($described['message'])->toBe('SQLSTATE[23000] driver code 1062; SQL: insert into `users` (`name`, `email`, `phone`, `amount`) values (?, ?, ?, ?)')
        ->and($described['previous']['message'])->toBe('SQLSTATE[23000] driver code 1062')
        ->and(p10kLeaks(json_encode($described)))->toBe([]);
    expect(collect($described['trace'])->every(fn ($f) => ! str_contains($f, base_path())))->toBeTrue();
});

it('hides deny-listed keys at any depth and personal data and figures in any text, keeping ids (L269.2)', function () {
    $masked = MaskSensitive::values([
        'password' => 's3cret-Pass1', 'plain_text_token' => '42|abcdefghijklmnopqrstuvwxyz0123', 'user_id' => 12345678, 'duration_ms' => 1234567,
        'payload' => ['answers' => ['gv' => 7340921]], 'nested' => ['deeper' => ['member_name' => 'Zebedee', 'total' => 7340921, 'ok' => true]],
        'note' => 'Call Zebedee', 'text' => 'Mail zebedee@example.org or +256 772 123 456 about 7,340,921 or 7340921; Bearer 42|abcdefghijklmnopqrstuvwxyz0123',
        'count' => 12, 'exception' => p10kQueryException(), 'object' => new ArrayObject(['secret' => 1]),
    ]);
    expect($masked['password'])->toBe(MaskSensitive::HIDDEN)->and($masked['plain_text_token'])->toBe(MaskSensitive::HIDDEN)
        ->and($masked['user_id'])->toBe(12345678)->and($masked['duration_ms'])->toBe(1234567)
        ->and($masked['payload'])->toBe(MaskSensitive::HIDDEN)
        ->and($masked['nested']['deeper'])->toBe(['member_name' => MaskSensitive::HIDDEN, 'total' => MaskSensitive::HIDDEN, 'ok' => true])
        ->and($masked['note'])->toBe(MaskSensitive::HIDDEN)->and($masked['count'])->toBe(12)
        ->and($masked['object'])->toBe('[ArrayObject]')
        ->and(p10kLeaks(json_encode($masked)))->toBe([]);
    expect(MaskSensitive::text('Report 2026-11 of church 12 took 340 ms'))->toBe('Report 2026-11 of church 12 took 340 ms');
});

it('writes the daily JSON log masked, with the request id, and the viewer shows it masked again (L269.1, L269.3, L269.5)', function () {
    /** @var TestCase $this */
    $directory = storage_path('framework/testing/observability');
    File::ensureDirectoryExists($directory);
    File::cleanDirectory($directory);
    // The configured daily channel, with its own formatter and tap (an on-demand Log::build channel
    // would get no tap: Laravel reads taps from the channel's configuration only).
    config(['logging.channels.daily.path' => $directory.DIRECTORY_SEPARATOR.'laravel.log', 'logging.channels.daily.level' => 'debug']);
    Log::forgetChannel('daily');
    $log = Log::channel('daily');

    $log->error('Saving failed for zebedee@example.org with 7,340,921', ['password' => 's3cret-Pass1', 'answers' => ['gv' => 7340921], 'exception' => p10kQueryException()]);
    $log->error(p10kQueryException()->getMessage(), ['exception' => p10kQueryException()]);
    // Monolog names the day's file by the real clock; the viewer reads the day of the app's clock,
    // which the suite holds at SUITE_NOW. So the test reads the file written and hands the viewer a copy.
    $daily = collect(File::files($directory))->first(fn ($f) => str_starts_with($f->getFilename(), 'laravel-'))?->getPathname();
    expect($daily)->not->toBeNull();
    $written = (string) file_get_contents($daily);
    expect(p10kLeaks($written))->toBe([])->and($written)->toContain('SQLSTATE[23000] driver code 1062');
    $file = LogReader::pathFor(now()->format('Y-m-d'));
    if (basename($file) !== basename($daily)) {
        copy($daily, $file);
    }
    // A line an older writer left unmasked is masked by the viewer.
    file_put_contents($file, json_encode(['message' => 'Old line for zebedee@example.org paid 7340921', 'context' => ['token' => 'abc'], 'level_name' => 'ERROR',
        'channel' => 'local', 'datetime' => now()->toIso8601String(), 'extra' => []])."\n", FILE_APPEND);

    p10SignIn(p10Owner());
    $page = p10Get('/logs')->assertOk()->assertSee('SQLSTATE[23000] driver code 1062')->assertSee('Old line for');
    expect(p10kLeaks((string) $page->getContent()))->toBe([]);
    p10Get('/logs?q=Old')->assertOk()->assertSee('Old line for');

    // During a request the line carries the request id and route.
    $this->getJson('/api/v1/config')->assertOk();
    app('request')->attributes->set('cuc.request_id', 'ABCDEFGHJKMN');
    $log->warning('inside a request');
    $last = json_decode((string) collect(explode("\n", trim((string) file_get_contents($daily))))->last(), true);
    expect($last['extra']['request_id'] ?? null)->toBe('ABCDEFGHJKMN');
});

it('scrubs a Sentry event: no body, cookie, header or query string, the user as an id, exceptions and breadcrumbs masked (L270.2)', function () {
    $exception = p10kQueryException();
    $event = Event::createEvent();
    $event->setMessage('Failed for zebedee@example.org', ['7340921']);
    $event->setRequest([
        'url' => 'https://api.example.org/api/v1/submissions?search=Zebedee', 'method' => 'POST', 'query_string' => 'search=Zebedee',
        'data' => ['answers' => ['gv' => 7340921]], 'cookies' => ['cuc_owner_session' => 'abc'], 'headers' => ['Authorization' => ['Bearer 42|abcdefghijklmnopqrstuvwxyz0123']],
        'env' => ['REMOTE_ADDR' => '41.210.9.9'],
    ]);
    $event->setUser(UserDataBag::createFromArray(['id' => 77, 'email' => 'zebedee@example.org', 'ip_address' => '41.210.9.9', 'username' => 'Zebedee']));
    $event->setExtra(['amount' => 7340921, 'note' => 'Zebedee']);
    $event->setContext('form', ['answers' => ['gv' => 7340921], 'member_name' => 'Zebedee']);
    $frame = new Frame('store', base_path('app/Http/Controllers/Api/V1/SubmissionController.php'), 10, null, null, ['member' => 'Zebedee', 'amount' => 7340921]);
    $bag = new ExceptionDataBag($exception, new Stacktrace([$frame]));
    $event->setExceptions([$bag]);
    $event->setBreadcrumb([new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'log', 'Paid 7,340,921 by zebedee@example.org', ['email' => 'zebedee@example.org'])]);

    $scrubbed = SentryScrubber::beforeSend($event, EventHint::fromArray(['exception' => $exception]));
    expect($scrubbed)->not->toBeNull();
    expect($scrubbed->getRequest())->toBe(['url' => 'https://api.example.org/api/v1/submissions', 'method' => 'POST'])
        ->and($scrubbed->getUser()?->getId())->toBe(77)->and($scrubbed->getUser()?->getEmail())->toBeNull()
        ->and($scrubbed->getUser()?->getIpAddress())->toBeNull()
        ->and($scrubbed->getExceptions()[0]->getValue())->toBe('SQLSTATE[23000] driver code 1062; SQL: insert into `users` (`name`, `email`, `phone`, `amount`) values (?, ?, ?, ?)')
        ->and($scrubbed->getExceptions()[0]->getStacktrace()->getFrames()[0]->getVars())->toBe([]);
    $all = json_encode([$scrubbed->getMessage(), $scrubbed->getMessageParams(), $scrubbed->getRequest(), $scrubbed->getExtra(), $scrubbed->getContexts(),
        array_map(fn (Breadcrumb $b) => [$b->getMessage(), $b->getMetadata()], $scrubbed->getBreadcrumbs()),
        array_map(fn (ExceptionDataBag $b) => $b->getValue(), $scrubbed->getExceptions())]);
    expect(p10kLeaks((string) $all))->toBe([]);

    $crumb = SentryScrubber::beforeBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_HTTP, 'http', 'GET 200', ['url' => '/x?phone=0772123456']));
    expect(p10kLeaks(json_encode([$crumb?->getMessage(), $crumb?->getMetadata()])))->toBe([]);
});

it('configures Sentry for exceptions only, without personal data, through the scrubber, and off without a DSN (L270.2)', function () {
    expect(config('sentry.dsn'))->toBeEmpty()
        ->and(config('sentry.send_default_pii'))->toBeFalse()
        ->and(config('sentry.traces_sample_rate'))->toBeNull()
        ->and(config('sentry.max_request_body_size'))->toBe('never')
        ->and(config('sentry.before_send'))->toBe([SentryScrubber::class, 'beforeSend'])
        ->and(config('sentry.before_breadcrumb'))->toBe([SentryScrubber::class, 'beforeBreadcrumb'])
        ->and(config('sentry.breadcrumbs.sql_bindings'))->toBeFalse()
        ->and(config('sentry.breadcrumbs.logs'))->toBeFalse();
    // The config stays cacheable: no closure in it.
    expect(var_export(config('sentry'), true))->not->toContain('Closure');
});
