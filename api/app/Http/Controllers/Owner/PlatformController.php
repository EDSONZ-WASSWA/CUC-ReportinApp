<?php

namespace App\Http\Controllers\Owner;

use App\Notifications\MailTestNotification;
use App\Services\AuditLogger;
use App\Services\Owner\PlatformInfo;
use App\Services\System\Releases;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** `/platform` (L272): versions, migrations, environment, drivers, releases; and three service checks. */
final class PlatformController extends OwnerController
{
    public function index(Request $request): Response
    {
        return $this->page($request, 'platform', [], 'platform', [
            'title' => __('owner.nav.platform'),
            'versions' => PlatformInfo::versions(),
            'migrations' => PlatformInfo::migrations(),
            'environment' => PlatformInfo::environment(),
            'drivers' => PlatformInfo::drivers(),
            'releases' => Releases::history(),
            'check' => session('check'),
        ]);
    }

    /** L272.4: one check, run when an owner presses it; the result and the time taken. */
    public function check(Request $request, string $service): RedirectResponse
    {
        $owner = $this->owner();
        $started = microtime(true);
        try {
            $ok = match ($service) {
                'mail' => self::mail($owner),
                'pdf' => str_starts_with((string) Pdf::loadHTML('<!doctype html><html><body><h1>Test</h1><p>One page.</p></body></html>')->output(), '%PDF'),
                'excel' => str_starts_with((string) Excel::raw(new class implements FromArray
                {
                    public function array(): array
                    {
                        return [['Test'], [1]];
                    }
                }, ExcelFormat::XLSX), 'PK'),
            };
        } catch (Throwable $e) {
            report($e);
            $ok = false;
        }
        $ms = (int) round((microtime(true) - $started) * 1000);
        AuditLogger::record('portal.service_check', null, $owner->id, null, null, ['service' => $service, 'ok' => $ok, 'ms' => $ms]);

        return redirect('/platform')->with('check', ['service' => $service, 'ok' => $ok, 'ms' => $ms]);
    }

    /** The phase 9 test email, to the owner's own address. */
    private static function mail(mixed $owner): bool
    {
        if (blank($owner->email)) {
            return false;
        }
        Notification::sendNow($owner, new MailTestNotification);

        return true;
    }
}
