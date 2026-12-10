<?php

namespace App\Http\Controllers;

use App\Http\Middleware\FoodDemoSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Retired demonstration links. Demonstration mode is now one server-side switch for every visitor (Global Demonstration Mode, see
 * App\Http\Middleware\FoodDemoSession), so a link grants nothing any more: an old link or QR code just opens the home page, which is
 * in demonstration mode exactly when the administrator has switched it on. Nothing is stored in the visitor's session.
 */
class FoodDemoLinkController extends Controller
{
    public function enter(Request $request, string $token): RedirectResponse
    {
        // The secret is in this URL only; the redirect takes it out of the address bar and the history.
        return redirect()->route('home')->header('Referrer-Policy', 'no-referrer');
    }

    public function leave(Request $request): RedirectResponse
    {
        $request->session()->forget(FoodDemoSession::LINK_KEY);

        return redirect()->route('home');
    }
}
