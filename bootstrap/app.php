<?php
// bootstrap/app.php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',  // THIS MUST BE PRESENT
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Register your auth.token middleware
        $middleware->alias([
            'auth.token' => \App\Http\Middleware\TokenAuth::class,
        ]);

        // The framework default is an unconditional route('login'), and this
        // app has no such route: an unauthenticated API call that did not send
        // Accept: application/json got a RouteNotFoundException (HTTP 500)
        // instead of a 401. Returning null means "do not redirect", which
        // leaves the AuthenticationException for the renderer below.
        $middleware->redirectGuestsTo(function (Request $request) {
            return $request->is('api/*') || $request->expectsJson()
                ? null
                : route('login');
        });
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // API clients (mobile + portal) do not always send an Accept header.
        // Without this, an unauthenticated request to /api/* would be handled
        // as a guest redirect to the non-existent `login` route and blow up
        // with a RouteNotFoundException instead of returning 401 JSON.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson()
        );

        // Uniform API error envelope:
        //   {"success": false, "message": "<safe message>", "errors": {...}?}
        // The real exception is still reported through the normal logging
        // channel; nothing internal is echoed back to the client.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            // Application code deliberately handed back a prepared response.
            if ($e instanceof HttpResponseException) {
                return null;
            }

            if ($e instanceof ValidationException) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                    'errors' => $e->errors(),
                ], $e->status);
            }

            if ($e instanceof AuthenticationException) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthenticated.',
                ], 401);
            }

            if ($e instanceof HttpExceptionInterface) {
                $status = $e->getStatusCode();

                $message = match (true) {
                    $status === 401 => 'Unauthenticated.',
                    $status === 403 => 'This action is unauthorized.',
                    // Covers both a missing route and a findOrFail() miss --
                    // Laravel converts ModelNotFoundException to a 404 whose
                    // message names the model class, which we do not echo.
                    $status === 404 => 'Resource not found.',
                    $status === 405 => 'Method not allowed.',
                    $status === 429 => 'Too many requests. Please slow down.',
                    $status >= 500 => 'Server error.',
                    default => $e->getMessage() !== '' ? $e->getMessage() : 'Request failed.',
                };

                return response()->json([
                    'success' => false,
                    'message' => $message,
                ], $status, $e->getHeaders());
            }

            return response()->json([
                'success' => false,
                'message' => 'Server error.',
            ], 500);
        });
    })->create();
