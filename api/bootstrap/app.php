<?php

use App\Services\HelperException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // An API with no login page: never redirect a guest, answer 401 (below).
        $middleware->redirectGuestsTo(fn (Request $request) => null);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(fn (AuthenticationException $e, Request $request) => response()->json(['message' => $e->getMessage()], 401));

        // The root helper / Cloudflare refused: a 422 with the reason, which the
        // panel shows as an error toast, rather than a 500 that hides it.
        // A refusal from the server (bad input, nginx -t failed, helper out of date) is an
        // answer for the admin, not an application error: shown as a 422, not logged.
        $exceptions->dontReport(HelperException::class);
        $exceptions->render(fn (HelperException $e, Request $request) => response()->json(['message' => $e->getMessage()], 422));
    })->create();
