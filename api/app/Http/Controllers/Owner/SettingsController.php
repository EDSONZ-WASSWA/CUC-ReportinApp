<?php

namespace App\Http\Controllers\Owner;

use App\Services\SettingsService;
use App\Support\Security\IpRanges;
use App\Support\Settings\Registry;
use App\Support\Settings\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/settings` (L278): the system settings, kept once for the deployment. A save is checked as a
 * whole and refused on any error; an allow-list that leaves out the address in use is refused
 * (`would_lock_out`). Every change writes `settings.update`.
 */
final class SettingsController extends OwnerController
{
    public function index(Request $request): Response
    {
        $settings = Settings::instance();
        $groups = [];
        foreach (Registry::portalKeys() as $key) {
            $entry = Registry::get($key);
            $groups[$entry['group']][] = [
                'key' => $key,
                'type' => $entry['type'],
                'field' => self::field($key),
                'value' => $settings->system($key),
                'default' => $entry['default'],
            ];
        }

        return $this->page($request, 'settings', [], 'settings', [
            'title' => __('owner.nav.settings'),
            'groups' => $groups,
            'address' => $request->ip(),
        ]);
    }

    public function save(Request $request): RedirectResponse|Response
    {
        return $this->attempt(function () use ($request) {
            $values = [];
            foreach (Registry::portalKeys() as $key) {
                $field = self::field($key);
                if (! $request->has($field)) {
                    continue;
                }
                $raw = $request->input($field);
                $type = Registry::get($key)['type'];
                $values[$key] = match ($type) {
                    'integer' => is_string($raw) && preg_match('/^-?\d{1,12}$/', trim($raw)) === 1 ? (int) trim($raw) : $raw,
                    'ip_list', 'lines' => self::lines($raw),
                    default => is_string($raw) ? trim($raw) : $raw,
                };
            }
            if (array_key_exists('portal.ip_allowlist', $values) && is_array($values['portal.ip_allowlist'])) {
                $valid = array_values(array_filter($values['portal.ip_allowlist'], fn ($i) => is_string($i) && IpRanges::valid($i)));
                if (count($valid) === count($values['portal.ip_allowlist']) && ! IpRanges::allows($valid, $request->ip())) {
                    throw ValidationException::withMessages([self::field('portal.ip_allowlist') => __('owner.settings.would_lock_out', ['ip' => (string) $request->ip()])]);
                }
            }
            $changed = SettingsService::update($this->owner(), $values, Registry::EDITOR_PORTAL);

            return redirect('/settings')->with('status', $changed === [] ? __('owner.saved_none') : __('owner.saved', ['count' => count($changed)]));
        }, '/settings');
    }

    /** The form field of a key (dots are not safe in a field name). */
    public static function field(string $key): string
    {
        return str_replace('.', '__', $key);
    }

    /** @return list<string>|mixed one item per non-empty line */
    private static function lines(mixed $raw): mixed
    {
        if (! is_string($raw)) {
            return $raw;
        }

        return array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $raw) ?: []), fn ($l) => $l !== ''));
    }
}
