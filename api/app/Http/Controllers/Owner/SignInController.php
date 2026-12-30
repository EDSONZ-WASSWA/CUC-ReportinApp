<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Owner\PortalSignIn;
use App\Support\Owner\PortalAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/** L267.2: the portal's sign-in pages. They write no `portal.view`; each step audits what it does. */
final class SignInController extends Controller
{
    public function __construct(private readonly PortalSignIn $signIn) {}

    public function show(Request $request): Response|RedirectResponse
    {
        if ($this->signedIn($request)) {
            return redirect('/');
        }

        return response()->view('owner.sign-in', ['step' => 'password']);
    }

    public function password(Request $request): RedirectResponse
    {
        $validator = Validator::make($request->only(['identifier', 'password']), [
            'identifier' => ['required', 'string', 'max:191'],
            'password' => ['required', 'string', 'max:200'],
        ]);
        if ($validator->fails()) {
            return redirect('/sign-in')->withErrors(['identifier' => __('owner.sign_in.fill_both')])->withInput($request->only('identifier'));
        }
        $refused = $this->signIn->password($request, (string) $request->input('identifier'), (string) $request->input('password'));
        if ($refused !== null) {
            return redirect('/sign-in')->withErrors(['identifier' => $refused])->withInput($request->only('identifier'));
        }

        return redirect('/sign-in/code');
    }

    public function showCode(Request $request): Response|RedirectResponse
    {
        if ($this->signIn->challenged($request) === null) {
            return redirect('/sign-in');
        }

        return response()->view('owner.sign-in', ['step' => 'code']);
    }

    public function code(Request $request): RedirectResponse
    {
        $code = $request->input('code');
        if (! is_string($code) || trim($code) === '' || mb_strlen($code) > 64) {
            return redirect('/sign-in/code')->withErrors(['code' => __('owner.sign_in.code_required')]);
        }
        $restart = false;
        $refused = $this->signIn->code($request, $code, $restart);
        if ($refused !== null) {
            return redirect($restart ? '/sign-in' : '/sign-in/code')->withErrors([$restart ? 'identifier' : 'code' => $refused]);
        }

        return redirect('/');
    }

    public function signOut(Request $request): RedirectResponse
    {
        $this->signIn->signOut($request);

        return redirect('/sign-in')->with('status', __('owner.sign_in.signed_out'));
    }

    private function signedIn(Request $request): bool
    {
        $user = Auth::guard('owner')->user();

        return $user instanceof User && $request->session()->has(PortalAccess::SIGNED_IN_AT);
    }
}
