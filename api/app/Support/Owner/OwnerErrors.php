<?php

namespace App\Support\Owner;

use App\Exceptions\AppException;
use App\Http\Middleware\Owner\OwnerPortalGate;
use App\Support\Observability\RequestId;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * The owner portal's errors (L266.2): a plain page with the status and the request id, never JSON
 * and never the exception's message (it is in the masked log). A refused form goes back to its
 * page with the errors, without the password or the code.
 */
final class OwnerErrors
{
    public static function render(Throwable $e, Request $request): ?Response
    {
        if ($e instanceof ValidationException) {
            return redirect()->to(url()->previous('/'))
                ->withErrors($e->errors())
                ->withInput($request->except(['password', 'password_confirmation', 'code', '_token']));
        }
        if ($e instanceof AuthenticationException) {
            return redirect('/sign-in');
        }
        $status = match (true) {
            $e instanceof HttpExceptionInterface => $e->getStatusCode(),
            $e instanceof TokenMismatchException => 419,
            $e instanceof AppException => $e->status,
            default => 500,
        };
        $message = match (true) {
            $e instanceof AppException => $e->getMessage(),
            in_array($status, [403, 404, 405, 419, 429, 503], true) => __("owner.errors.{$status}"),
            default => __('owner.errors.500'),
        };
        $response = response()->view('owner.error', [
            'status' => $status,
            'message' => $message,
            'requestId' => RequestId::for($request),
        ], $status);
        if ($e instanceof HttpExceptionInterface) {
            foreach (['Retry-After'] as $header) {
                if (isset($e->getHeaders()[$header])) {
                    $response->headers->set($header, (string) $e->getHeaders()[$header]);
                }
            }
        }

        return OwnerPortalGate::withHeaders($response);
    }
}
