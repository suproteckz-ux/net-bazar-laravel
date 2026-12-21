<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class IoPhotosAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) config('suppliers.io.token');
        if (strlen($token) < 32) {
            return response()->json(['error' => 'not_configured'], 503);
        }
        if (! hash_equals('Bearer '.$token, (string) $request->header('Authorization'))) {
            return response()->json(['error' => 'forbidden'], 403);
        }

        return $next($request);
    }
}
