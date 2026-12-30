<?php

namespace App\Http\Controllers\Owner;

use App\Models\DeviceSyncState;
use App\Models\RequestSample;
use App\Services\SettingsService;
use App\Support\Settings\Registry;
use App\Support\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** `/app-health` and `/app-versions` (L270): stuck devices, failed sends, the versions in use. */
final class AppHealthController extends OwnerController
{
    private const VERSION_KEYS = ['app.min_version.android', 'app.min_version.ios', 'app.store_url.android', 'app.store_url.ios'];

    public function __invoke(Request $request): Response
    {
        $day = CarbonImmutable::now()->subDay();
        $devices = DeviceSyncState::withoutGlobalScope('conference')
            ->where(fn ($q) => $q->where('oldest_queued_at', '<', $day)->orWhere('failed', '>', 0))
            ->orderByDesc('reported_at')->limit(200)->get();
        $failed = RequestSample::query()->where('status', '>=', 400)
            ->where(fn ($q) => $q->where('route', 'like', 'api/v1/submissions%')->orWhere('route', 'like', '%attachments%'))
            ->orderByDesc('id')->limit(self::PER_PAGE)->get();

        return $this->page($request, 'app_health', [], 'app-health', [
            'title' => __('owner.nav.app_health'),
            'sentryUrl' => (string) Settings::instance()->system('portal.sentry_url'),
            'devices' => $devices,
            'failed' => $failed,
        ]);
    }

    public function versions(Request $request): Response
    {
        $since = CarbonImmutable::now()->subDays(30);
        $inUse = DB::table('personal_access_tokens')
            ->where(fn ($q) => $q->where('last_used_at', '>=', $since)->orWhere(fn ($q) => $q->whereNull('last_used_at')->where('created_at', '>=', $since)))
            ->groupBy('client', 'app_version', 'app_build')
            ->selectRaw('client, app_version, app_build, count(distinct tokenable_id) as people')
            ->orderBy('client')->orderByDesc('people')->get();
        $settings = Settings::instance();

        return $this->page($request, 'app_versions', [], 'app-versions', [
            'title' => __('owner.nav.app_versions'),
            'inUse' => $inUse,
            'values' => array_combine(self::VERSION_KEYS, array_map(fn ($k) => (string) $settings->system($k), self::VERSION_KEYS)),
        ]);
    }

    public function saveVersions(Request $request): Response|RedirectResponse
    {
        return $this->attempt(function () use ($request) {
            // L283.12: only the fields sent; a field left out keeps its value.
            $values = [];
            foreach (self::VERSION_KEYS as $key) {
                $field = str_replace('.', '_', $key);
                if ($request->has($field)) {
                    $values[$key] = trim((string) $request->input($field, ''));
                }
            }
            $changed = SettingsService::update($this->owner(), $values, Registry::EDITOR_PORTAL);

            return redirect('/app-versions')->with('status', $changed === [] ? __('owner.saved_none') : __('owner.saved', ['count' => count($changed)]));
        }, '/app-versions');
    }
}
