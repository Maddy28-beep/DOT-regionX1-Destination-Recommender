<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Every browser gets an opaque random token so visits can be counted
        // and saved places remembered without collecting anything personal.
        $middleware->web(append: [
            \App\Http\Middleware\EnsureVisitorToken::class,
            \App\Http\Middleware\FoodDemoSession::class,
            \App\Http\Middleware\EnsureCurrentFoodDemonstrationMode::class,
            \App\Http\Middleware\HideSampleWording::class,
            \App\Http\Middleware\SecurityHeaders::class,
        ]);

        // Demonstration mode must be decided before route model binding looks up a {destination} or {restaurant}: otherwise the
        // lookup runs with the previous value and a demonstration record's page is a 404 on the first request of a process.
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Http\Middleware\FoodDemoSession::class,
        );

        // Global and first, so a request through a public tunnel is turned away before
        // any route middleware (such as the admin login redirect) can answer it.
        $middleware->prepend(\App\Http\Middleware\RestrictTunnelToSurvey::class);

        // A tunnel client (cloudflared, ngrok) connects from this machine and forwards
        // the original scheme, so generated links stay https instead of http.
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);

        /*
         * Most guarded routes in this app are portal routes (DOT Admin /
         * establishment partner), so an unauthenticated hit belongs at the
         * portal login screen by default. The one exception is the optional
         * tourist account area under /account -- a guest bounced from there
         * belongs at the tourist login, not the DOT/partner one.
         *
         * This has to be configured HERE, not from a service provider.
         * withMiddleware() installs the framework default,
         * redirectGuestsTo(fn () => route('login')), inside an
         * afterResolving(HttpKernel) hook -- and this app defines no route
         * named "login". Whether a provider-registered override survives
         * depends on whether the HTTP kernel resolves before or after
         * providers boot: it does in a normal web request, but not under the
         * test kernel, where the default won and a guest hit died with
         * "Route [login] not defined" instead of redirecting. Setting it in
         * this closure runs after the default and always wins.
         */
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('account/*')
            ? route('account.login')
            : route('portal.login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Nothing is open for the tourist's dates and preferences: say so and send them back to adjust, instead of
        // an error page.
        $exceptions->render(function (\App\Exceptions\NoDestinationsAvailable $e, Request $request) {
            $title = 'No open places for this trip';
            $detail = 'Every place that fits is closed on those dates or out of range. Try other dates or a wider distance.';

            if ($request->expectsJson()) {
                return response()->json(['message' => $title.'. '.$detail], 422);
            }

            return redirect()->route('plan.edit')->with(\App\Support\Toast::error($title, $detail));
        });
    })->create();
