<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class PortalAuthController extends Controller
{
    public function showLogin(): View
    {
        return view('auth.portal-login');
    }

    /**
     * One sign-in for everyone. The account decides where it leads: a DOT admin goes to the admin overview and an approved
     * partner to the establishment overview. The old "portal" field is still honoured when a caller sends it (it limits
     * the attempt to that one kind of account), but the form no longer asks for it.
     */
    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'portal' => ['nullable', 'in:establishment,admin'],
            'identifier' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $portal = $data['portal'] ?? null;
        // Letter case and stray spaces never matter in an e-mail address (registration treats them as the same too).
        $typed = trim($data['identifier']);
        $email = \App\Models\User::whereRaw('lower(email) = ?', [mb_strtolower($typed)])->orderByRaw('email = ? desc', [$typed])->value('email') ?? $typed;
        $credentials = ['email' => $email, 'password' => $data['password']];
        $remember = $request->boolean('remember');

        // Admin first. A failed attempt on a real admin account is written to the audit log by the Failed listener; an
        // e-mail that is not an admin account leaves nothing behind, so a partner signing in does not fill the log.
        if ($portal !== 'establishment') {
            if (Auth::guard('admin')->attempt($credentials, $remember)) {
                $request->session()->regenerate();

                return redirect()->intended(route('admin.overview'));
            }

            if ($portal === 'admin') {
                return back()->withErrors(['identifier' => 'Invalid DOT Admin credentials.'])->onlyInput('identifier');
            }
        }

        // Check the password first. Telling someone an account is "still pending" before they have proved it is
        // theirs would let anyone find out which e-mail addresses are registered, and in what state.
        if (! Auth::guard('establishment')->validate($credentials)) {
            return back()->withErrors(['identifier' => 'Those credentials do not match our records.'])->onlyInput('identifier');
        }

        $account = \App\Models\EstablishmentAccount::where('email', $email)->first();

        if (! $account || $account->status !== 'approved') {
            return back()
                ->withErrors(['identifier' => $account?->status === 'rejected'
                    ? 'This establishment account was not approved, so it cannot sign in. Contact DOT Region XI if you think this is a mistake.'
                    : 'This establishment account is still pending. DOT Region XI has to approve it before you can sign in.'])
                ->onlyInput('identifier');
        }

        Auth::guard('establishment')->attempt($credentials, $remember);

        $request->session()->regenerate();

        return redirect()->intended(route('establishment.overview'));
    }

    public function logout(Request $request): RedirectResponse
    {
        if (Auth::guard('admin')->check()) {
            Auth::guard('admin')->logout();
        }

        if (Auth::guard('establishment')->check()) {
            Auth::guard('establishment')->logout();
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('portal.login');
    }
}
