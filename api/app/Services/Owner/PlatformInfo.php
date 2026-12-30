<?php

namespace App\Services\Owner;

use App\Services\System\Releases;
use App\Services\SystemHealth;
use Dotenv\Dotenv;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The portal's Platform page (L272): versions, migrations (read only), the environment with every
 * value hidden but the listed ones, the drivers, and the release history.
 */
final class PlatformInfo
{
    /** L272.3: shown with their values. */
    public const SHOWN = [
        'APP_ENV', 'APP_DEBUG', 'APP_URL', 'LOG_CHANNEL', 'LOG_STACK', 'LOG_LEVEL', 'QUEUE_CONNECTION', 'CACHE_STORE',
        'SESSION_DRIVER', 'MAIL_MAILER', 'FILESYSTEM_DISK', 'DB_CONNECTION', 'OWNER_PORTAL_HOST',
    ];

    /**
     * Every key of deploy/.env.production.example (a test keeps the two in step). Only "set" or
     * "not set" is shown for a key that is not in SHOWN.
     */
    public const TEMPLATE_KEYS = [
        'APP_NAME', 'APP_ENV', 'APP_KEY', 'APP_DEBUG', 'APP_URL', 'FRONTEND_URL', 'TRUSTED_PROXIES', 'APP_LOCALE',
        'APP_FALLBACK_LOCALE', 'APP_FAKER_LOCALE', 'APP_MAINTENANCE_DRIVER', 'BCRYPT_ROUNDS', 'LOG_CHANNEL', 'LOG_STACK',
        'LOG_DEPRECATIONS_CHANNEL', 'LOG_LEVEL', 'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME',
        'DB_PASSWORD', 'SESSION_DRIVER', 'SESSION_LIFETIME', 'SESSION_ENCRYPT', 'SESSION_PATH', 'SESSION_DOMAIN',
        'BROADCAST_CONNECTION', 'FILESYSTEM_DISK', 'QUEUE_CONNECTION', 'CACHE_STORE', 'MEMCACHED_HOST', 'REDIS_CLIENT',
        'REDIS_HOST', 'REDIS_PASSWORD', 'REDIS_PORT', 'MAIL_MAILER', 'MAIL_SCHEME', 'MAIL_HOST', 'MAIL_PORT',
        'MAIL_USERNAME', 'MAIL_PASSWORD', 'MAIL_FROM_ADDRESS', 'MAIL_FROM_NAME', 'AWS_ACCESS_KEY_ID',
        'AWS_SECRET_ACCESS_KEY', 'AWS_DEFAULT_REGION', 'AWS_BUCKET', 'AWS_USE_PATH_STYLE_ENDPOINT', 'SEED_PASSWORD',
        'BACKUP_PUBLIC_KEY', 'OWNER_ALERT_EMAILS', 'CUC_APP_VERSION', 'EXPO_ACCESS_TOKEN', 'VAPID_PUBLIC_KEY',
        'VAPID_PRIVATE_KEY', 'VAPID_SUBJECT',
        // Phase 10.
        'OWNER_PORTAL_HOST', 'SENTRY_LARAVEL_DSN', 'SENTRY_ENVIRONMENT',
    ];

    /** @return array<string, mixed> */
    public static function versions(): array
    {
        $release = Releases::current();

        return SystemHealth::versions() + [
            'release' => $release,
            'expo_sdk' => Releases::expoSdk(),
            'builds' => DB::table('personal_access_tokens')->whereNotNull('app_version')
                ->where('last_used_at', '>=', now()->subDays(30))
                ->groupBy('client', 'app_version', 'app_build')->orderBy('client')
                ->selectRaw('client, app_version, app_build, count(*) as sessions')->get()->all(),
        ];
    }

    /** @return list<array{migration: string, batch: ?int}> every migration file, with its batch or null (pending) */
    public static function migrations(): array
    {
        try {
            $migrator = app('migrator');
            $files = array_keys($migrator->getMigrationFiles(array_merge($migrator->paths(), [database_path('migrations')])));
            $ran = $migrator->getRepository()->repositoryExists()
                ? DB::table(config('database.migrations.table', 'migrations'))->pluck('batch', 'migration')->all() : [];
        } catch (Throwable) {
            return [];
        }
        sort($files);

        return array_map(fn (string $m) => ['migration' => $m, 'batch' => isset($ran[$m]) ? (int) $ran[$m] : null], $files);
    }

    /** @return list<array{key: string, shown: bool, value: ?string, set: bool}> */
    public static function environment(): array
    {
        $file = self::envFile();
        $out = [];
        foreach (array_values(array_unique([...self::SHOWN, ...self::TEMPLATE_KEYS])) as $key) {
            $value = array_key_exists($key, $file) ? $file[$key] : env($key);
            $value = is_bool($value) ? ($value ? 'true' : 'false') : ($value === null ? null : (string) $value);
            $shown = in_array($key, self::SHOWN, true);
            $out[] = ['key' => $key, 'shown' => $shown, 'value' => $shown ? $value : null, 'set' => $value !== null && $value !== ''];
        }

        return $out;
    }

    /** @return array<string, string> */
    public static function drivers(): array
    {
        $mailer = (string) config('mail.default');

        return [
            'database' => (string) config('database.default'),
            'cache' => (string) config('cache.default'),
            'queue' => (string) config('queue.default'),
            'session' => (string) config('session.driver'),
            'mail' => (string) config("mail.mailers.{$mailer}.transport", $mailer),
            'filesystem' => (string) config('filesystems.default'),
            'log' => (string) config('logging.default').' ('.implode(', ', (array) config('logging.channels.stack.channels', [])).')',
            'sentry' => filled(config('sentry.dsn')) ? 'on' : 'off',
        ];
    }

    /** @return array<string, ?string> the .env file's values, read only to tell set from not set */
    private static function envFile(): array
    {
        $path = app()->environmentFilePath();
        try {
            return is_readable($path) ? Dotenv::parse((string) file_get_contents($path)) : [];
        } catch (Throwable) {
            return [];
        }
    }
}
