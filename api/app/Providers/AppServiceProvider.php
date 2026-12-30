<?php

namespace App\Providers;

use App\Services\Export\PaperPrint;
use App\Services\Export\Qr\QrRenderer;
use App\Services\Export\Qr\SvgQrRenderer;
use App\Services\ReportingRules;
use App\Services\Structure\StructureTimeline;
use App\Services\Translations\Terms;
use App\Support\CurrentConference;
use App\Support\IdleTokens;
use App\Support\Observability\SlowQueries;
use App\Support\Security\BreachedPasswordVerifier;
use App\Support\Settings\Settings;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as ViewInstance;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(CurrentConference::class);
        // Per-request memo of reporting-policy values (D33-D35).
        $this->app->scoped(ReportingRules::class);
        // Per-request memo of conference settings (L2).
        $this->app->scoped(Settings::class);
        $this->app->scoped(Terms::class);
        // Per-request memo of the dated structure: placements and retirements (L17, L19).
        $this->app->scoped(StructureTimeline::class);
        // The QR code of printed reports and the paper view (D13, L112, L132): SVG by chillerlan/php-qrcode (D86).
        $this->app->singleton(QrRenderer::class, SvgQrRenderer::class);
        // L240.4: Password::uncompromised() with a short timeout and every miss logged. `extend`, as
        // Laravel's validation provider is deferred and binds its own verifier when first asked.
        $this->app->extend(UncompromisedVerifier::class, fn ($verifier, $app) => new BreachedPasswordVerifier(
            $app->make(HttpFactory::class), BreachedPasswordVerifier::TIMEOUT_SECONDS,
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        IdleTokens::register();

        // The PDF of a report draws the paper model (L109); the print extras (logo file, verify link,
        // table placement) are derived from it here, so every caller passes only the model.
        View::composer('reports.submission', function (ViewInstance $view) {
            if (! $view->offsetExists('print')) {
                $view->with('print', PaperPrint::extras($view->getData()));
            }
        });

        // Forgot and reset password share one budget: 5 requests a minute per IP address (D46).
        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(5)->by('password-reset:'.$request->ip()));
        // Changing a password checks the current one: 6 tries a minute per account (D46, D76).
        // Public configuration and translations (L12, L16): 60 a minute per IP address.
        RateLimiter::for('config', fn (Request $request) => Limit::perMinute(60)->by('config:'.$request->ip()));
        // L252.2: the system status page's test email, 3 an hour per account.
        RateLimiter::for('mail-test', fn (Request $request) => Limit::perHour(3)->by('mail-test:'.($request->user()?->id ?? $request->ip())));
        // Opening a printed report by its verify code (L112): 30 a minute per user.
        RateLimiter::for('verify', fn (Request $request) => Limit::perMinute(30)->by('verify:'.($request->user()?->id ?? $request->ip())));
        RateLimiter::for('password-change', fn (Request $request) => Limit::perMinute(6)->by('password-change:'.($request->user()?->id ?? $request->ip())));
        // Paper scans on a form request (phase 5, B5): 20 uploads a minute per user.
        RateLimiter::for('request-files', fn (Request $request) => Limit::perMinute(20)->by('request-files:'.($request->user()?->id ?? $request->ip())));
        // L211.7: shared hosting has little CPU. A compiled PDF or Excel: 10 a minute per user.
        RateLimiter::for('compiled-files', fn (Request $request) => Limit::perMinute(10)->by('compiled-files:'.($request->user()?->id ?? $request->ip())));
        // L218.3: the JSON compile, which the zone summary screen loads on every zone or form opened: 30 a minute per user, its own count.
        RateLimiter::for('compiled-json', fn (Request $request) => Limit::perMinute(30)->by('compiled-json:'.($request->user()?->id ?? $request->ip())));
        // An announcement's attachment: 10 uploads a minute per user; a save without a file is not counted.
        RateLimiter::for('announcement-uploads', fn (Request $request) => $request->hasFile('attachment')
            ? Limit::perMinute(10)->by('announcement-uploads:'.($request->user()?->id ?? $request->ip()))
            : Limit::none());
        // Phase 11 (L303.2): the givers type-ahead, 120 a minute per user (a typing treasurer).
        RateLimiter::for('giver-search', fn (Request $request) => Limit::perMinute(120)->by('giver-search:'.($request->user()?->id ?? $request->ip())));

        // ---- Phase 10.
        // L268.6: a query slower than health.slow_query_ms is written to the slow-query file.
        SlowQueries::listen();
        // L270.6: the offline queue's state, 30 an hour per session.
        RateLimiter::for('sync-health', fn (Request $request) => Limit::perHour(30)
            ->by('sync-health:'.($request->user()?->currentAccessToken()?->getKey() ?? $request->ip())));
        // L276.2: the uptime check, 60 a minute per address, is throttled in Api\V1\HealthController
        // after its database check (L283.14).
        // L267.2: the portal's sign-in forms, 20 a minute per address (the account locks still apply).
        RateLimiter::for('owner-sign-in', fn (Request $request) => Limit::perMinute(20)->by('owner-sign-in:'.$request->ip()));
    }
}
