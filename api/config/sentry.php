<?php

use App\Support\Logging\SentryScrubber;

/**
 * Sentry for the API (phase 10, L270.2, D90): exceptions only, never performance, logs or
 * personal data. With no SENTRY_LARAVEL_DSN nothing is sent. Every event and breadcrumb passes
 * through SentryScrubber, the deny list of MaskSensitive (L269.2): no body, cookie, header, query
 * string, binding, token, password, figure or member's name leaves the server (L277).
 *
 * Based on the package's own file (sentry/sentry-laravel 4.x, `config/sentry.php`).
 *
 * @see https://docs.sentry.io/platforms/php/guides/laravel/configuration/options/
 */
return [

    // Only this variable: the SDK's generic SENTRY_DSN is not read, so it cannot switch Sentry on by accident.
    'dsn' => env('SENTRY_LARAVEL_DSN'),

    'release' => env('SENTRY_RELEASE'),

    // Empty: the Laravel environment (APP_ENV).
    'environment' => env('SENTRY_ENVIRONMENT'),

    'sample_rate' => 1.0,

    // No performance monitoring or profiling (the free plan; L270.2).
    'traces_sample_rate' => null,
    'profiles_sample_rate' => null,
    'enable_logs' => false,
    'enable_metrics' => false,

    // No user email, IP address, cookies or headers.
    'send_default_pii' => false,

    // No request body, whatever its size.
    'max_request_body_size' => 'never',

    'before_send' => [SentryScrubber::class, 'beforeSend'],
    'before_breadcrumb' => [SentryScrubber::class, 'beforeBreadcrumb'],

    'ignore_transactions' => [
        '/up',
        '/api/v1/health',
    ],

    // Breadcrumbs that could carry figures or names are not collected at all.
    'breadcrumbs' => [
        'logs' => false,
        'cache' => false,
        'livewire' => false,
        'sql_queries' => false,
        'sql_bindings' => false,
        'queue_info' => true,
        'command_info' => false,
        'http_client_requests' => false,
        'notifications' => false,
    ],

    'crons' => [
        'monitor_scheduled_tasks' => false,
        'exclude_scheduled_tasks' => [],
    ],

    'tracing' => [
        'queue_job_transactions' => false,
        'queue_jobs' => false,
        'sql_queries' => false,
        'sql_bindings' => false,
        'sql_origin' => false,
        'views' => false,
        'livewire' => false,
        'http_client_requests' => false,
        'cache' => false,
        'redis_commands' => false,
        'notifications' => false,
        'missing_routes' => false,
        'continue_after_response' => false,
        'gen_ai' => false,
        'default_integrations' => false,
    ],

];
