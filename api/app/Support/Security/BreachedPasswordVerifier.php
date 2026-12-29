<?php

namespace App\Support\Security;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\NotPwnedVerifier;
use Throwable;

/**
 * The verifier behind Laravel's `Password::uncompromised()` (L240.4), bound in AppServiceProvider.
 * As Laravel's, it sends only the first 5 characters of the password's SHA-1 (k-anonymity) and
 * accepts the password when the service cannot be reached. It differs in two ways: it waits at most
 * a few seconds (shared hosting, a person waiting at the form), and every miss is logged, never the
 * password or its hash.
 */
final class BreachedPasswordVerifier extends NotPwnedVerifier
{
    public const TIMEOUT_SECONDS = 5;

    /** @return Collection<int, string> the "SUFFIX:COUNT" lines for the prefix, empty on a miss */
    protected function search($hashPrefix)
    {
        try {
            $response = $this->factory->withHeaders(['Add-Padding' => 'true'])
                ->timeout($this->timeout)
                ->get('https://api.pwnedpasswords.com/range/'.$hashPrefix);
            if ($response->successful()) {
                return str($response->body())->trim()->explode("\n")->filter(fn ($line) => str_contains($line, ':'));
            }
            Log::warning('The breached-password check could not be reached; the password was accepted.', ['status' => $response->status()]);
        } catch (Throwable $e) {
            Log::warning('The breached-password check could not be reached; the password was accepted.', ['error' => class_basename($e)]);
        }

        return collect();
    }
}
