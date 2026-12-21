<?php

namespace App\Http\Middleware;

use App\Services\CatalogFilters;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CatalogVariants
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($response->isSuccessful() && array_intersect(CatalogFilters::KEYS, array_keys($request->query()))) {
            $response->headers->set('X-Robots-Tag', 'noindex, follow', false);
        }

        return $response;
    }
}
