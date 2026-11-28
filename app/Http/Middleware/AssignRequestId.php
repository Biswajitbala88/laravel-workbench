<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global middleware (runs for every request, even unmatched routes).
 *
 * Gives each request an id: the caller's X-Request-Id if it looks sane
 * (so a gateway / frontend can correlate), otherwise a new UUID.
 * Context::add() puts it on every log line for this request AND on queued
 * jobs dispatched by it, so one id follows the order from HTTP → queue → mail.
 */
class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = $request->header('X-Request-Id');

        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9._-]{8,128}$/', $id)) {
            $id = (string) Str::uuid();
        }

        Context::add('request_id', $id);

        $response = $next($request);
        $response->headers->set('X-Request-Id', $id);

        return $response;
    }
}
