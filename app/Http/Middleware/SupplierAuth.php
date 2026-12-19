<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class SupplierAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $mode = config('suppliers.io.mode');
        $token = (string) config('suppliers.io.token');
        if (! in_array($mode, ['validate', 'pilot', 'full'], true)) {
            return response()->json(['error' => 'disabled'], 404);
        }
        if (strlen($token) < 32 || hash_equals((string) config('kaspi.api_token'), $token)) {
            return response()->json(['error' => 'not_configured'], 503);
        }
        if (! hash_equals('Bearer '.$token, (string) $request->header('Authorization'))) {
            return response()->json(['error' => 'forbidden'], 403);
        }
        $action = $request->segment(4);
        if ($mode === 'validate' && ! in_array($action, ['state', 'validate'], true)) {
            return response()->json(['error' => 'read_only'], 403);
        }
        try {
            $response = $next($request);
        } catch (HttpExceptionInterface $e) {
            $response = response()->json(['error' => 'supplier_request_rejected'], $e->getStatusCode());
        } catch (\Throwable $e) {
            Log::error('supplier.failure', ['source' => 'io', 'action' => $action, 'type' => $e::class]);
            $response = response()->json(['error' => 'sync_failed'], 500);
        }
        Log::info('supplier.sync', ['source' => 'io', 'action' => $action, 'status' => $response->getStatusCode()]);

        return $response;
    }
}
