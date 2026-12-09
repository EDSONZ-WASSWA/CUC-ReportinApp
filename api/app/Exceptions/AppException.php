<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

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

    public function render(): JsonResponse
    {
        return response()->json(
            ['error' => ['code' => $this->errorCode, 'message' => $this->getMessage(), 'details' => $this->details]],
            $this->status,
            $this->headers,
        );
    }
}
