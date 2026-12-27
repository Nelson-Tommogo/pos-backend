<?php

namespace App\Http;

use Closure;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class EnsureActiveSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $plainTextToken = $request->bearerToken();
        if ($plainTextToken !== null) {
            $token = DB::table('personal_access_tokens')
                ->where('token', hash('sha256', $plainTextToken))
                ->first(['id', 'last_used_at', 'created_at']);

            if ($token !== null) {
                $lastActivity = $token->last_used_at ?? $token->created_at;
                if ($lastActivity !== null
                    && CarbonImmutable::parse($lastActivity)->lessThanOrEqualTo(now()->subMinutes(60))) {
                    DB::table('personal_access_tokens')->where('id', $token->id)->delete();
                    abort(401, 'Your session expired after 60 minutes of inactivity. Please log in again.');
                }
            }
        }

        return $next($request);
    }
}
