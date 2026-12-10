<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Final response veto only. Agent 1's middleware remains the sole mode resolver. */
final class EnsureCurrentFoodDemonstrationMode
{
    public function handle(Request $request, Closure $next): Response
    {
        $foodPath = $request->is('plan', 'plan/*', 'restaurants', 'restaurants/*');
        $demonstration = (bool) config('food_restrictions.demo_mode');
        $response = $next($request);
        if ($foodPath && $demonstration && !FoodDemoSession::currentlyOn()) {
            // Do not return HTML, JSON, a saved link or an export produced with a stale demonstration snapshot.
            $message = 'Demonstration mode changed while this request was running. Reload and generate a new itinerary.';
            $response = $request->expectsJson() ? response()->json(['message' => $message], 409) : response($message, 409);
        }
        if ($foodPath) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
