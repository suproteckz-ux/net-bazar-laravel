<?php

namespace App\Http\Controllers\Api;

use App\Services\ChairsImport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ChairsController
{
    public function __invoke(Request $request, ChairsImport $service)
    {
        $mode  = config('suppliers.chairs.mode');
        $token = (string) $request->bearerToken();
        $daily = $request->isMethod('patch');

        abort_unless($mode === 'catalog' || ($mode === 'offers' && $daily), 404);
        abort_unless(
            ($request->isSecure() || app()->runningUnitTests()) &&
            strlen($token) >= 40 &&
            hash_equals((string) config('suppliers.chairs.hash'), hash('sha256', $token)) &&
            ! hash_equals((string) config('suppliers.io.token'), $token) &&
            ! hash_equals((string) config('suppliers.io.offers_hash'), hash('sha256', $token)) &&
            ! hash_equals((string) config('suppliers.vivid.hash'), hash('sha256', $token)),
            403
        );

        abort_unless($request->isJson(), 415);
        $body = json_decode($request->getContent(), true);

        // daily: article/price/quantity rows, up to 5 000
        // full:  complete rows, up to 200
        abort_unless(
            is_array($body) && count($body) === 3 &&
            is_string($body['operation'] ?? null) && Str::isUuid($body['operation']) &&
            is_int($body['revision'] ?? null) && $body['revision'] > 0 &&
            is_array($body['rows'] ?? null) && array_is_list($body['rows']) &&
            count($body['rows']) > 0 && count($body['rows']) <= ($daily ? 5000 : 200),
            422
        );

        $digest = hash('sha256', $request->method().$request->getContent());

        return DB::transaction(function () use ($daily, $service, $body, $digest) {
            $identity = ['supplier_code' => 'chairs', 'operation_id' => $body['operation']];
            $ops = DB::table('supplier_operations');

            if (! $ops->insertOrIgnore($identity + ['digest' => $digest, 'action' => $daily ? 'offers' : 'catalog'])) {
                $old = DB::table('supplier_operations')->where($identity)->lockForUpdate()->first();
                abort_unless($old && $old->digest === $digest && $old->result, 409);

                return json_decode($old->result, true);
            }

            $service->applyRows($body['rows'], $body['revision'], $daily);
            $receipt = ['operation' => $body['operation'], 'count' => count($body['rows']),
                        'conflicts' => $service->getConflicts()];
            DB::table('supplier_operations')->where($identity)->update(['result' => json_encode($receipt)]);

            return $receipt;
        }, 3);
    }
}
