<?php

namespace App\Exceptions;

use App\Support\Owner\OwnerHost;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A typed, expected failure. Rendered as { error: { code, message, details } } with a translated
 * message; the stable `code` lets the app show its own wording.
 */
class AppException extends Exception
{
    /** @param array<string, mixed> $replace */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        array $replace = [],
        public readonly mixed $details = null,
        public readonly array $headers = [],
    ) {
        parent::__construct(__("cuc.errors.{$errorCode}", $replace));
    }

    public static function forbidden(string $code = 'forbidden'): self
    {
        return new self(403, $code);
    }

    public static function notFound(string $code = 'not_found'): self
    {
        return new self(404, $code);
    }

    /** A code whose message is a fuller sentence of the catalogue (the same code, more words). */
    public static function worded(int $status, string $code, string $messageKey, array $replace = [], mixed $details = null): self
    {
        $e = new self($status, $code, details: $details);
        $e->message = __("cuc.errors.{$messageKey}", $replace);

        return $e;
    }

    /**
     * Phase 10 (L274.3): `503 maintenance`, worded with the window's own English text, its texts per
     * language in the details; the app asks again after a minute.
     *
     * @param  array{message: array{en: string, lg: ?string}, started_at: ?string, expected_end_at: ?string}  $window
     */
    public static function maintenance(array $window): self
    {
        $e = new self(503, 'maintenance', details: [
            'message' => $window['message'], 'started_at' => $window['started_at'], 'expected_end_at' => $window['expected_end_at'],
        ], headers: ['Retry-After' => '60']);
        if (($window['message']['en'] ?? '') !== '') {
            $e->message = $window['message']['en'];
        }

        return $e;
    }

    public static function conflict(string $code, mixed $details = null): self
    {
        return new self(409, $code, details: $details);
    }

    public static function invalid(string $code, ?string $field = null, array $replace = [], ?string $message = null): self
    {
        $e = new self(422, $code, $replace, details: $field ? ['field' => $field] : null);
        if ($message !== null) {
            $e->message = $message;
        }

        return $e;
    }

    /**
     * 422 `warnings_unacknowledged` (L182): the message still names the first warning (older
     * clients read it); the details list every unacknowledged warning as `warnings: [{id, message}]`.
     *
     * @param  list<array<string, mixed>>  $warnings  the checks' findings (`id`, `message`)
     */
    public static function warningsUnacknowledged(array $warnings): self
    {
        $list = array_values(array_map(fn (array $w) => ['id' => (string) $w['id'], 'message' => (string) $w['message']], $warnings));
        $first = $list[0]['message'] ?? '';

        return new self(422, 'warnings_unacknowledged', ['warning' => $first],
            details: ['field' => 'answers', 'warning' => $first, 'warnings' => $list]);
    }

    /** On the owner portal's host the portal renders its own page instead (phase 10, OwnerErrors). */
    public function render(?Request $request = null): ?JsonResponse
    {
        if ($request !== null && OwnerHost::matches($request)) {
            return null;
        }

        return response()->json(
            ['error' => ['code' => $this->errorCode, 'message' => $this->getMessage(), 'details' => $this->details]],
            $this->status,
            $this->headers,
        );
    }
}
