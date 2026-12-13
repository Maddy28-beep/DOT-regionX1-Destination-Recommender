<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** A partner whose access DOT has taken away is signed out on the next page, not only refused at the next sign-in. */
class EnsurePartnerApproved
{
    public function handle(Request $request, Closure $next): Response
    {
        $account = $request->user('establishment');

        if ($account && $account->status !== 'approved') {
            Auth::guard('establishment')->logout();
            $message = 'This partner account no longer has access. Contact DOT Region XI if you think this is a mistake.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], 401)
                : redirect()->route('portal.login')->withErrors(['identifier' => $message]);
        }

        return $next($request);
    }
}
