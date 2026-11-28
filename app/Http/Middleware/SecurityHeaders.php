<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Defensive headers for a JSON API (api middleware group).
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;

        // Never let a browser sniff JSON into HTML/JS.
        $headers->set('X-Content-Type-Options', 'nosniff');
        // An API response has no business being framed or loading anything.
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
        $headers->set('Referrer-Policy', 'no-referrer');

        // Responses to authenticated requests are private: no shared/proxy/browser cache.
        if ($request->bearerToken() !== null) {
            $headers->set('Cache-Control', 'no-store, private');
        }

        // HSTS only means something over HTTPS (and must not be sent over HTTP).
        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        // Don't advertise the PHP version.
        $headers->remove('X-Powered-By');
        if (! headers_sent()) {
            header_remove('X-Powered-By');
        }

        return $response;
    }
}
