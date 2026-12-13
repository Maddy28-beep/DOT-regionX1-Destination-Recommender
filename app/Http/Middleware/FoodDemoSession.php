<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Demonstration mode: decides, on every web request, whether config('food_restrictions.demo_mode') is on.
 *
 * Exactly two things can turn it on:
 *   - the server's own setting (FOOD_DEMO_MODE), meant for a local demonstration copy and off on the live site; or
 *   - Global Demonstration Mode (Features::GLOBAL_DEMO_MODE, a row in feature_flags that only a signed-in DOT administrator changes,
 *     from Admin\AdminFoodDemoController). It is read afresh on every request, so it holds on every device and browser, survives
 *     restarts, and switching it off returns everyone to ordinary mode on their next page.
 * Nothing a visitor holds can turn it on or keep it on: the old per-session administrator switch and demonstration links are retired,
 * and their session leftovers are cleared here. Search-engine and link-preview robots stay in ordinary mode even when it is on, so no
 * demonstration record is indexed, and a demonstration record's page also says noindex. Whatever turned it on, the per-request value
 * config('food_restrictions.demo_mode') is the one setting the rest of the application reads.
 */
class FoodDemoSession
{
    public const KEY = 'food_demo_mode';

    /** Session key holding the id of the demonstration link this visitor entered through (never the secret). */
    public const LINK_KEY = 'food_demo_link';

    public function handle(Request $request, Closure $next): Response
    {

        // The server-side global switch is the only thing that turns demonstration mode on for visitors. The earlier per-session switch
        // and demonstration links no longer do: their leftovers are cleared, so an old session or link can never keep it on (or turn it on).
        if ($request->hasSession()) {
            $request->session()->forget([self::KEY, self::LINK_KEY]);
        }

        $on = self::currentlyOn() && ! self::isCrawler($request);
        if ($on) {
            $request->attributes->set('food_demo_global', true);
        }

        // Both historical simulation origins use the same authoritative web switch.
        // A cached legacy flag must neither hide seeded fixtures while ON nor leak them while OFF/crawling.
        config(['food_restrictions.demo_mode' => $on, 'food_restrictions.synthetic_dietary' => $on]);
        \App\Support\DemoDietaryDataset::flush();

        $response = $next($request);

        // A demonstration record is never for search engines, however it was reached.
        if ($on && self::showsDemonstrationRecord($request)) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }

    /**
     * Whether demonstration mode is on for the site right now, read afresh (no cache): the administrator's stored switch when there is
     * one, so an explicit OFF wins over everything, including the server's FOOD_DEMO_MODE; without a stored switch, FOOD_DEMO_MODE (off
     * on the live site), which is also used if the database cannot be read (so the live site fails closed, in ordinary mode). Long-running work (a plan being generated) can call this before
     * saving to notice that the switch changed mid-request; the request's own config value is never changed after this middleware.
     */
    public static function currentlyOn(): bool
    {
        if (! app()->bound('food_demo.server')) {
            app()->instance('food_demo.server', (bool) config('food_restrictions.demo_mode'));
        }

        return \App\Support\Features::stored(\App\Support\Features::GLOBAL_DEMO_MODE) ?? (bool) app('food_demo.server');
    }

    /** Search-engine and link-preview robots: they always get the ordinary site. */
    public static function isCrawler(Request $request): bool
    {
        return (bool) preg_match('/bot|crawl|spider|slurp|bingpreview|facebookexternalhit|embedly|quora link preview|whatsapp|telegrambot|google-inspectiontool|lighthouse/i',
            (string) $request->userAgent());
    }

    private static function showsDemonstrationRecord(Request $request): bool
    {
        foreach (['destination', 'restaurant'] as $parameter) {
            $model = $request->route()?->parameter($parameter);
            if ($model instanceof \Illuminate\Database\Eloquent\Model && $model->getAttribute('is_demonstration')) {
                return true;
            }
        }

        return false;
    }
}
