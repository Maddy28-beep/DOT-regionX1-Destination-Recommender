<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Demonstration mode for the food-restrictions feature, for one signed-in DOT administrator's own session.
 *
 * The made-up dietary dataset (App\Support\DemoDietaryDataset) takes part in recommendations only when config
 * food_restrictions.demo_mode is on. Two things can turn it on: the server's own setting (FOOD_DEMO_MODE, meant for a local copy and off
 * everywhere else), or this middleware, which turns it on for a request only when ALL of these hold: the visitor is signed in as a DOT
 * administrator, and has switched demonstration mode on in their session (Admin\FoodDemoController); or the visitor entered through a
 * demonstration link an administrator issued (App\Http\Controllers\FoodDemoLinkController) that is still active. Anyone else, an ordinary tourist, an
 * establishment owner, a crawler, a queued job, never has it, whatever they send: the flag lives in the server-side session, not in the
 * URL or a cookie they control. Signing out ends it. The server's own value is restored on every request so nothing carries over.
 */
class FoodDemoSession
{
    public const KEY = 'food_demo_mode';

    /** Session key holding the id of the demonstration link this visitor entered through (never the secret). */
    public const LINK_KEY = 'food_demo_link';

    public function handle(Request $request, Closure $next): Response
    {
        // The server's own setting, read once per application instance (before any request here changes it) and restored on every request.
        if (! app()->bound('food_demo.server')) {
            app()->instance('food_demo.server', (bool) config('food_restrictions.demo_mode'));
        }
        $server = app('food_demo.server');

        $on = $server;

        if (! $server && $request->hasSession() && $request->session()->get(self::KEY) === true) {
            if ($request->user('admin')) {
                $on = true;
            } else {
                $request->session()->forget(self::KEY); // signed out or never an administrator: the switch is gone
            }
        }

        // A visitor who came in through a demonstration link has it for as long as that link is still active, checked on every request, so
        // revoking or expiring the link ends it at once. It carries no sign-in and no rights: only this flag.
        if (! $on && $request->hasSession() && ($linkId = $request->session()->get(self::LINK_KEY)) !== null) {
            $link = \App\Models\FoodDemoLink::find($linkId);

            if ($link && $link->isActive()) {
                $on = true;
                $request->attributes->set('food_demo_via_link', true);
            } else {
                $request->session()->forget(self::LINK_KEY);
            }
        }

        config(['food_restrictions.demo_mode' => $on]);
        \App\Support\DemoDietaryDataset::flush();

        return $next($request);
    }
}
