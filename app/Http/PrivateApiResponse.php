<?php

namespace App\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PrivateApiResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $response = $next($request);
        } catch (\Throwable $exception) {
            if (! $request->is('api/v1/*')) {
                throw $exception;
            }

            $response = app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->render($request, $exception);
        }

        if ($request->is('api/*')) {
            $response->headers->set('Cache-Control', 'private, no-store');
            $response->headers->set('X-Content-Type-Options', 'nosniff');
        }

        return ApiResponseEnvelope::wrap($response, $request);
    }
}
