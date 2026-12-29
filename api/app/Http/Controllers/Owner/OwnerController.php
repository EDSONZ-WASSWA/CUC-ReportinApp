<?php

namespace App\Http\Controllers\Owner;

use App\Exceptions\AppException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The owner portal's pages (L266 to L278). Each page read is audited `portal.view {page, filters}`
 * (L267.5): the page and the filters given, never what the page found. No page shows report
 * content or a member's giving (D2, L277).
 */
abstract class OwnerController extends Controller
{
    /** At most this many rows a page. */
    protected const PER_PAGE = 100;

    /**
     * L281: the query parameters that are free text (a search box). They can hold a member's name,
     * an email or a phone, so `portal.view` records only their length (`<key>_length`).
     */
    protected const FREE_TEXT = ['q'];

    protected function owner(): User
    {
        $user = Auth::guard('owner')->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    /**
     * Renders a page and audits the read.
     *
     * @param  list<string>  $filterKeys  the query parameters that are the page's filters
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $recorded  more of the entry's filters, set by the page (`/users`: `found`)
     */
    protected function page(Request $request, string $page, array $filterKeys, string $view, array $data = [], array $recorded = []): Response
    {
        AuditLogger::record('portal.view', null, $this->owner()->id, null, null,
            ['page' => $page, 'filters' => (object) [...self::filters($request, $filterKeys), ...$recorded]]);

        return $this->view($view, $data + ['page' => $page, 'query' => $request->query()]);
    }

    /** Renders a view without an audit entry (a result or confirm page whose action is audited). */
    protected function view(string $view, array $data = [], int $status = 200): Response
    {
        return response()->view("owner.{$view}", $data, $status);
    }

    /**
     * The filters given, each value at most 200 characters (L267.5); a free-text one only as its
     * length (L281).
     *
     * @param  list<string>  $keys
     * @return array<string, string|int>
     */
    protected static function filters(Request $request, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $value = $request->query($key);
            if (is_array($value)) {
                $value = implode(',', array_filter($value, 'is_scalar'));
            }
            $value = trim((string) $value);
            if ($value === '') {
                continue;
            }
            if (in_array($key, self::FREE_TEXT, true)) {
                $out[$key.'_length'] = mb_strlen($value);
            } else {
                $out[$key] = mb_substr($value, 0, 200);
            }
        }

        return $out;
    }

    /** A query value as a clean one-line string of at most $max characters, or null. */
    protected static function text(Request $request, string $key, int $max = 200): ?string
    {
        $value = $request->query($key);
        if (! is_string($value)) {
            return null;
        }
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', $value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /** A query value as a positive whole number, or null. */
    protected static function number(Request $request, string $key): ?int
    {
        $value = $request->query($key);

        return is_string($value) && preg_match('/^\d{1,18}$/', $value) === 1 ? (int) $value : null;
    }

    /**
     * Runs an action; a refusal goes back to $back with its message, never as JSON.
     *
     * @param  callable(): (Response|RedirectResponse)  $action
     */
    protected function attempt(callable $action, string $back): Response|RedirectResponse
    {
        try {
            return $action();
        } catch (ValidationException $e) {
            return redirect($back)->withErrors($e->errors())->withInput(self::safeInput(request()));
        } catch (AppException $e) {
            return redirect($back)->withErrors(['action' => $e->getMessage()])->withInput(self::safeInput(request()));
        }
    }

    /** What may be shown again in a form: never a password, a code or a token. */
    protected static function safeInput(Request $request): array
    {
        return $request->except(['password', 'password_confirmation', 'code', '_token', 'token']);
    }
}
