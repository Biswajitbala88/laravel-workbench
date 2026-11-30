<?php

use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\EnsureIdempotency;
use App\Http\Middleware\SecurityHeaders;
use App\Support\ConcurrencyErrors;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // API-only app: never redirect unauthenticated API requests to a
        // (non-existent) "login" route; let them render as a JSON 401.
        $middleware->redirectGuestsTo(
            fn (Request $request) => $request->is('api/*') ? null : route('login'),
        );

        // Global: runs before routing, so even 404s get an X-Request-Id.
        $middleware->prepend(AssignRequestId::class);
        $middleware->api(append: [SecurityHeaders::class]);

        $middleware->alias([
            'idempotent' => EnsureIdempotency::class,
            // Sanctum token abilities: "abilities" = needs all, "ability" = needs any.
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Clean JSON 404s for the API (no exception class, file or stack trace).
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            $previous = $e->getPrevious();
            $message = $previous instanceof ModelNotFoundException
                ? Str::headline(class_basename($previous->getModel())).' not found.'
                : 'Resource not found.';

            return response()->json(['message' => $message], 404);
        });

        // A deadlock that survived DB::transaction(attempts: 3) is a temporary
        // condition, not a bug in the request: 503 + Retry-After, not a 500.
        // It is still reported (logged) by the default handler.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*') || ! (new ConcurrencyErrors)->is($e)) {
                return null;
            }

            return response()->json(['message' => 'The server is busy. Please retry the request.'], 503)
                ->header('Retry-After', '1');
        });
    })->create();
