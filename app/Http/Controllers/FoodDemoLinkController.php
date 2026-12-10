<?php

namespace App\Http\Controllers;

use App\Http\Middleware\FoodDemoSession;
use App\Models\FoodDemoLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The public side of a demonstration link: opening it turns the demonstration dataset on for this browser only (a flag in its own
 * session, no account, no administrative rights), and leaving ends it. A link that is unknown, expired or revoked looks the same to the
 * visitor, so nothing can be learned by guessing.
 */
class FoodDemoLinkController extends Controller
{
    public function enter(Request $request, string $token): RedirectResponse|Response
    {
        $link = strlen($token) >= 32 ? FoodDemoLink::findBySecret($token) : null;

        if (! $link || ! $link->isActive()) {
            return response()->view('food-demo.link-invalid', [], 410)->header('Referrer-Policy', 'no-referrer');
        }

        $request->session()->put(FoodDemoSession::LINK_KEY, $link->id);
        $link->forceFill(['last_used_at' => now()])->save();
        $link->increment('uses');

        // The secret is in this URL only; the redirect takes it out of the address bar and the history.
        return redirect()->route('plan.choose')->header('Referrer-Policy', 'no-referrer');
    }

    public function leave(Request $request): RedirectResponse
    {
        $request->session()->forget(FoodDemoSession::LINK_KEY);

        return redirect()->route('home');
    }
}
