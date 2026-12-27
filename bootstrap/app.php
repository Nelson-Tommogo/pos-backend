<?php

use App\Http\ApiResponseEnvelope;
use App\Http\EnsureActiveSession;
use App\Http\OpaqueApiIds;
use App\Http\PrivateApiResponse;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(PrivateApiResponse::class);
        $middleware->appendToGroup('api', OpaqueApiIds::class);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, EnsureActiveSession::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->respond(function (
            \Symfony\Component\HttpFoundation\Response $response,
            \Throwable $exception,
            Request $request,
        ): \Symfony\Component\HttpFoundation\Response {
            if ($request->is('api/*')) {
                $response->headers->set('Cache-Control', 'private, no-store');
                $response->headers->set('X-Content-Type-Options', 'nosniff');
            }

            return ApiResponseEnvelope::wrap($response, $request);
        });
        $exceptions->render(function (UniqueConstraintViolationException $exception, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'A record with the same unique value already exists.'], 409);
            }
        });
    })->create();
