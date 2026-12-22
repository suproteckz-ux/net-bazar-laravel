<?php

use App\Http\Controllers\Api\CatalogSyncController;
use App\Http\Controllers\Api\KaspiEnrichmentController;
use Illuminate\Support\Facades\Route;

Route::middleware(['kaspi.auth', 'throttle:300,1'])
    ->prefix('kaspi')
    ->group(function () {
        Route::get('/candidates',        [KaspiEnrichmentController::class, 'candidates']);
        Route::post('/content',          [KaspiEnrichmentController::class, 'storeContent']);
        Route::get('/widget-candidates', [KaspiEnrichmentController::class, 'widgetCandidates']);
        Route::post('/widget-result',    [KaspiEnrichmentController::class, 'storeWidgetResult']);
    });

Route::middleware(['kaspi.auth', 'throttle:300,1'])
    ->group(function () {
        Route::post('/catalog/products', [CatalogSyncController::class, 'upsertProducts']);
        Route::post('/media/images',     [CatalogSyncController::class, 'uploadImage']);
    });

Route::prefix('suppliers/io')->middleware([\App\Http\Middleware\IoPhotosAuth::class, 'throttle:120,1'])
    ->group(function () {
        Route::post('clean-photos', [\App\Http\Controllers\Api\IoCleanPhotosController::class, 'store']);
        Route::post('clean-photos/check', [\App\Http\Controllers\Api\IoCleanPhotosController::class, 'check']);
        Route::get('clean-photos/status', [\App\Http\Controllers\Api\IoCleanPhotosController::class, 'status']);
    });

Route::prefix('suppliers/io')->middleware([\App\Http\Middleware\SupplierAuth::class, 'throttle:300,1'])
    ->controller(\App\Http\Controllers\Api\SupplierController::class)
    ->group(function () {
        Route::get('state', 'state');
        Route::put('parts/{hash}', 'part')->where('hash','[a-f0-9]{64}');
        Route::post('validate', 'validatePlan');
        Route::put('categories', 'categories');
        Route::put('products', 'products');
        Route::patch('offers', 'offers');
    });
Route::match(['get', 'patch'], 'suppliers/io/daily', \App\Http\Controllers\Api\DailyOffersController::class)
    ->middleware('throttle:30,1,io05');

Route::match(['post', 'patch'], 'suppliers/vivid', \App\Http\Controllers\Api\VividController::class)->middleware('throttle:180,1');
Route::match(['post', 'patch'], 'suppliers/chairs', \App\Http\Controllers\Api\ChairsController::class)->middleware('throttle:180,1');
