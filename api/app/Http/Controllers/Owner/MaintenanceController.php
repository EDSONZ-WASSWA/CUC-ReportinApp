<?php

namespace App\Http\Controllers\Owner;

use App\Models\MaintenanceWindow;
use App\Services\System\Maintenance;
use App\Support\ConferenceClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/** `/maintenance` (L274.3): maintenance mode with a message, behind a confirm page; the IT admins are told. */
final class MaintenanceController extends OwnerController
{
    public function index(Request $request): Response
    {
        return $this->page($request, 'maintenance', [], 'maintenance', [
            'title' => __('owner.nav.maintenance'),
            'current' => Maintenance::current(),
            'past' => MaintenanceWindow::query()->with(['starter:id,name', 'ender:id,name'])->orderByDesc('id')->limit(50)->get(),
            'timezone' => ConferenceClock::timezone(),
        ]);
    }

    /** The confirm page: the values to switch on, or switching off. */
    public function confirm(Request $request): Response|RedirectResponse
    {
        // L283.8: the read is audited as `{confirm: on|off}`, never with the message.
        if ($request->query('off') === '1') {
            return $this->page($request, 'maintenance', [], 'maintenance-confirm', ['title' => __('owner.maintenance.confirm_off'), 'off' => true, 'values' => []],
                ['confirm' => 'off']);
        }
        $validator = self::validator($request->query());
        if ($validator->fails()) {
            return redirect('/maintenance')->withErrors($validator)->withInput($request->query());
        }

        return $this->page($request, 'maintenance', [], 'maintenance-confirm', [
            'title' => __('owner.maintenance.confirm_on'), 'off' => false, 'values' => $validator->validated(),
        ], ['confirm' => 'on']);
    }

    public function start(Request $request): RedirectResponse|Response
    {
        return $this->attempt(function () use ($request) {
            $input = self::validator($request->all())->validate();
            $end = filled($input['expected_end_at'] ?? null)
                ? CarbonImmutable::parse($input['expected_end_at'], ConferenceClock::timezone())->utc() : null;
            Maintenance::start($this->owner(), trim($input['message_en']), filled($input['message_lg'] ?? null) ? trim($input['message_lg']) : null, $end);

            return redirect('/maintenance')->with('status', __('owner.maintenance.on'));
        }, '/maintenance');
    }

    public function end(): RedirectResponse
    {
        Maintenance::end($this->owner());

        return redirect('/maintenance')->with('status', __('owner.maintenance.off'));
    }

    /** @param  array<string, mixed>  $values */
    private static function validator(array $values): \Illuminate\Validation\Validator
    {
        return Validator::make($values, [
            'message_en' => ['required', 'string', 'min:3', 'max:'.Maintenance::MESSAGE_MAX, 'not_regex:/[\x00-\x1F\x7F]/'],
            'message_lg' => ['nullable', 'string', 'max:'.Maintenance::MESSAGE_MAX, 'not_regex:/[\x00-\x1F\x7F]/'],
            'expected_end_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
        ], attributes: (array) __('owner.maintenance.attributes')); // L283.16: never a raw field name
    }
}
