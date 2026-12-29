<?php

namespace App\Support\Logging;

use Illuminate\Database\QueryException;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use PDOException;
use Throwable;

/**
 * L269.2: runs on every log record before it is written, on every channel, and on every Sentry
 * event (L270.2). It replaces with `[hidden]`:
 * - the value of any context or extra key in the deny list (passwords, tokens, secrets, codes,
 *   answers, values, amounts, names, emails, phones, notes, bodies, reasons and the like);
 * - emails, phone numbers, bearer and Sanctum tokens, amounts with thousands separators, decimals
 *   with 2 to 4 places (L283.4) and long digit runs in any text, the message included. Times and
 *   IP addresses are left as they are.
 * An exception becomes its class, a masked message, its file and line and its frames (file and
 * line only, never arguments). A QueryException is logged with its SQLSTATE, its driver code and
 * its SQL with placeholders, never its bindings: Laravel's own message writes the bound values in.
 */
final class MaskSensitive implements ProcessorInterface
{
    public const HIDDEN = '[hidden]';

    /** Keys whose value is always hidden (lower-cased, exact). */
    public const DENY_KEYS = [
        'password', 'password_confirmation', 'current_password', 'new_password', 'token', 'plain_text_token',
        'access_token', 'refresh_token', 'secret', 'totp_secret', 'code', 'otp', 'recovery_code', 'recovery_codes',
        'challenge', 'authorization', 'cookie', 'cookies', 'answers', 'values', 'value', 'amount', 'amounts',
        'name', 'names', 'email', 'emails', 'phone', 'phones', 'note', 'notes', 'body', 'content', 'reason',
        'description', 'resolution', 'bindings', 'identifier', 'address', 'giver', 'givers', 'member', 'members',
        'figures', 'summary', 'message_body', 'headers', 'input', 'payload',
    ];

    /** Keys that hide their value when they contain one of these. */
    public const DENY_PARTS = ['password', 'secret', 'token', 'authorization', 'cookie', 'api_key', 'apikey'];

    /** Keys that hide their value when they end with one of these. */
    public const DENY_SUFFIXES = ['_name', '_email', '_phone', '_amount', '_note', '_reason', '_answers'];

    /** Deepest level read; anything below is hidden. */
    private const DEPTH = 8;

    /** @var list<array{0: string, 1: string}> pattern, replacement */
    private const PATTERNS = [
        // Bearer and Sanctum tokens (`12|AbC…`).
        ['/\bBearer\s+[A-Za-z0-9._~+\/=|-]+/i', 'Bearer '.self::HIDDEN],
        ['/\b\d+\|[A-Za-z0-9]{20,}/', self::HIDDEN],
        // Emails.
        ['/[A-Z0-9._%+-]+@[A-Z0-9-]+(?:\.[A-Z0-9-]+)*\.[A-Z]{2,}/i', self::HIDDEN],
        // Phones written with a leading + or 0 and spaces or dashes (+256 772 123 456, 0772-123456).
        ['/(?:\+\d{1,3}|(?<![\w.])0)\d{0,3}(?:[\s-]?\d{2,4}){2,}/', self::HIDDEN],
        // Amounts with thousands separators (1,250 and 1,250,000; L283.4).
        ['/\b\d{1,3}(?:,\d{3})+(?:\.\d+)?\b/', self::HIDDEN],
        // Decimals with 2 to 4 places (45000.0000, 12.50; L283.4), never part of a time (10:15:00.25),
        // an IP address or a version (41.210.9.9, 1.22.3).
        ['/(?<![\d.:])\d+\.\d{2,4}(?![\d.])/', self::HIDDEN],
        // Long digit runs: phone numbers without separators, account numbers, plain amounts.
        ['/\b\d{6,}(?:\.\d+)?\b/', self::HIDDEN],
    ];

    public function __invoke(LogRecord $record): LogRecord
    {
        $context = $record->context;
        $message = $record->message;
        $exception = $context['exception'] ?? null;
        if ($exception instanceof Throwable) {
            $context['exception'] = self::exception($exception);
            // Laravel logs an exception with its message, which for a query holds the bound values.
            if ($message === $exception->getMessage()) {
                $message = $context['exception']['message'];
            }
        }

        return $record->with(
            message: self::text($message),
            context: self::values($context),
            extra: self::values($record->extra),
        );
    }

    /** A text with every email, phone, token, separated amount and long digit run hidden. */
    public static function text(string $text): string
    {
        foreach (self::PATTERNS as [$pattern, $replacement]) {
            $text = (string) preg_replace($pattern, $replacement, $text);
        }

        return $text;
    }

    /**
     * Every value of an array, at any depth: a deny-listed key's value hidden, texts masked,
     * exceptions described, objects named by their class only.
     *
     * @param  array<mixed>  $values
     * @return array<mixed>
     */
    public static function values(array $values, int $depth = 0): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            if (is_string($key) && self::denied($key)) {
                $out[$key] = $value === null ? null : self::HIDDEN;

                continue;
            }
            // An id stays readable however large it grows; any other number of 6 digits or more could
            // be a figure, as a long digit run in a text (L269.2).
            $out[$key] = is_int($value) && is_string($key) && ($key === 'id' || str_ends_with($key, '_id') || str_ends_with($key, '_ms'))
                ? $value
                : self::value($value, $depth);
        }

        return $out;
    }

    public static function denied(string $key): bool
    {
        $key = strtolower($key);
        if (in_array($key, self::DENY_KEYS, true)) {
            return true;
        }
        foreach (self::DENY_PARTS as $part) {
            if (str_contains($key, $part)) {
                return true;
            }
        }
        foreach (self::DENY_SUFFIXES as $suffix) {
            if (str_ends_with($key, $suffix)) {
                return true;
            }
        }

        return false;
    }

    private static function value(mixed $value, int $depth): mixed
    {
        return match (true) {
            is_string($value) => self::text($value),
            is_int($value) => abs($value) >= 100000 ? self::HIDDEN : $value,
            is_float($value) => abs($value) >= 100000 ? self::HIDDEN : $value,
            is_bool($value), $value === null => $value,
            $value instanceof Throwable => self::exception($value),
            is_array($value) => $depth >= self::DEPTH ? self::HIDDEN : self::values($value, $depth + 1),
            is_object($value) => '['.get_class($value).']',
            default => self::HIDDEN,
        };
    }

    /**
     * An exception as it may be logged: class, masked message, code, file and line, and its frames
     * (file and line, class and function, never arguments), with the exception it wraps.
     *
     * @return array<string, mixed>
     */
    public static function exception(Throwable $e, int $depth = 0): array
    {
        $out = [
            'class' => get_class($e),
            'message' => self::message($e),
            // L283.4: `driver_code`, as `code` is a deny-listed key (sign-in codes) and would hide it.
            'driver_code' => is_int($e->getCode()) ? $e->getCode() : (string) $e->getCode(),
            'file' => self::path($e->getFile()).':'.$e->getLine(),
            'trace' => array_values(array_map(
                fn (array $frame) => trim(self::path((string) ($frame['file'] ?? '')).':'.($frame['line'] ?? '')
                    .' '.($frame['class'] ?? '').($frame['type'] ?? '').($frame['function'] ?? '')),
                array_slice($e->getTrace(), 0, 30),
            )),
        ];
        $previous = $e->getPrevious();
        if ($previous !== null && $depth < 2) {
            $out['previous'] = self::exception($previous, $depth + 1);
        }

        return $out;
    }

    /** An exception's message, masked; a database error by its codes and its SQL with placeholders only. */
    public static function message(Throwable $e): string
    {
        if ($e instanceof QueryException) {
            $info = $e->errorInfo ?? [];

            return self::text(sprintf('SQLSTATE[%s] driver code %s; SQL: %s',
                (string) ($info[0] ?? $e->getCode()), (string) ($info[1] ?? '-'), mb_substr($e->getSql(), 0, 2000)));
        }
        if ($e instanceof PDOException) {
            $info = $e->errorInfo ?? [];

            return sprintf('SQLSTATE[%s] driver code %s', (string) ($info[0] ?? $e->getCode()), (string) ($info[1] ?? '-'));
        }

        return self::text($e->getMessage());
    }

    /** A path relative to the application, so the server's folders are not shown. */
    private static function path(string $path): string
    {
        $base = base_path().DIRECTORY_SEPARATOR;

        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }
}
