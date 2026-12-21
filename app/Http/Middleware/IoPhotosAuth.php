<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class IoPhotosAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        // Reuse IO_OFFERS_SHA256 (already set for io05 daily sync) with the same
        // hash-based check as DailyOffersController — no extra .env entry needed.
        $hash = (string) config('suppliers.io.offers_hash');
        if (! preg_match('/^[a-f0-9]{64}$/D', $hash)) {
            return response()->json(['error' => 'not_configured'], 503);
        }
        $bearer = $request->bearerToken();
        if (! $bearer || ! hash_equals($hash, hash('sha256', $bearer))) {
            return response()->json(['error' => 'forbidden'], 403);
        }

        return $next($request);
    }
}
