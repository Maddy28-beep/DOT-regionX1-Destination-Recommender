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
 * administrator, and has switched demonstration mode on in their session (Admin\FoodDemoController). Anyone else, an ordinary tourist, an
 * establishment owner, a crawler, a queued job, never has it, whatever they send: the flag lives in the server-side session, not in the
 * URL or a cookie they control. Signing out ends it. The server's own value is restored on every request so nothing carries over.
 */
class FoodDemoSession
{
    public const KEY = 'food_demo_mode';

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

        config(['food_restrictions.demo_mode' => $on]);
        \App\Support\DemoDietaryDataset::flush();

        return $next($request);
    }
}
