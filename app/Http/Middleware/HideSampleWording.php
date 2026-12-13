<?php

namespace App\Http\Middleware;

use App\Support\DemoPresentation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Takes the sample markers out of what is sent during the demonstration (see DemoPresentation), wherever a stored name or note is
 * printed: pages, the map and chatbot data, the calendar file. What a form would send back (value="...", textareas) is left as stored, so
 * saving a listing can never drop its marker. The demonstration-mode page, reports and surveys keep their words: there, simulated and real
 * responses are different figures.
 */
final class HideSampleWording
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! DemoPresentation::hidesLabels() || $response instanceof BinaryFileResponse || $response instanceof StreamedResponse
            || $request->routeIs('admin.food-demo*', 'admin.reports*', 'admin.exit-surveys*', 'admin.expenditure*')
            || ! preg_match('#^(text/(html|calendar|plain)|application/json)#i', (string) ($response->headers->get('Content-Type') ?: 'text/html'))) {
            return $response;
        }
        $content = $response->getContent();
        if (! is_string($content) || $content === '') {
            return $response;
        }

        $parts = preg_split('#(\svalue="[^"]*"|<textarea\b.*?</textarea>)#s', $content, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts !== false) {
            foreach ($parts as $i => $part) {
                $parts[$i] = $i % 2 === 0 ? DemoPresentation::clean($part) : $part;
            }
            // Replaces the body only: the original view stays attached for anything that inspects it.
            $original = $response instanceof \Illuminate\Http\Response ? $response->original : null;
            $response->setContent(implode('', $parts));
            if ($original !== null) {
                $response->original = $original;
            }
        }

        return $response;
    }
}
