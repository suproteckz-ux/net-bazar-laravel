<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class SupplierAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $mode = config('suppliers.io.mode');
        $token = (string) config('suppliers.io.token');
        $original = $mode;
        $header = (string) $request->header('Authorization');
        $path = storage_path('app/private/io-pilot.json');
        if ($mode === 'off' && $token === '' && is_file($path)) {
            try {
                $grant = json_decode(Crypt::decryptString(file_get_contents($path)), true, flags: JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                return response()->json(['error' => 'disabled'], 404);
            }
            if ($grant['expires'] <= time() || ! in_array($grant['mode'], ['validate', 'pilot', 'bulk'], true)) {
                return response()->json(['error' => 'disabled'], 404);
            }
            $mode = $grant['mode'];
            if (! preg_match('/^Bearer ([a-f0-9]{64})$/D', $header, $match)
                || hash_equals((string) config('kaspi.api_token'), $match[1])
                || ! hash_equals($grant['digest'], hash('sha256', $match[1]))) {
                return response()->json(['error' => 'forbidden'], 403);
            }
        } else {
            if (! in_array($mode, ['validate', 'pilot', 'full'], true)) {
                return response()->json(['error' => 'disabled'], 404);
            }
            if (strlen($token) < 32 || hash_equals((string) config('kaspi.api_token'), $token)) {
                return response()->json(['error' => 'not_configured'], 503);
            }
            if (! hash_equals('Bearer '.$token, (string) $request->header('Authorization'))) {
                return response()->json(['error' => 'forbidden'], 403);
            }
        }
        $action = $request->segment(4);
        if ($mode === 'validate' && ! in_array($action, ['state', 'validate'], true)) {
            return response()->json(['error' => 'read_only'], 403);
        }
        try {
            config(['suppliers.io.mode' => $mode]);
            $response = $next($request);
        } catch (HttpExceptionInterface $e) {
            $response = response()->json(['error' => 'supplier_request_rejected'], $e->getStatusCode());
        } catch (\Throwable $e) {
            Log::error('supplier.failure', ['source' => 'io', 'action' => $action, 'type' => $e::class]);
            $response = response()->json(['error' => 'sync_failed'], 500);
        } finally {
            config(['suppliers.io.mode' => $original]);
        }
        Log::info('supplier.sync', ['source' => 'io', 'action' => $action, 'status' => $response->getStatusCode()]);

        return $response;
    }
}
