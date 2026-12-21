<?php

use App\Http\Controllers\EngravedBeadProcurementContractController;
use App\Http\Controllers\ExternalAgentLifestyleController;
use App\Http\Controllers\ExternalAgentProcurementController;
use App\Http\Controllers\ExternalAgentProductController;
use App\Http\Controllers\ExternalAgentStockPredictionController;
use App\Http\Controllers\ProcurementPredictionController;
use App\Http\Controllers\ShopifyAnalyticsExportController;
use App\Http\Middleware\RequireExternalAgentToken;
use Illuminate\Support\Facades\Route;

Route::middleware([RequireExternalAgentToken::class])->prefix('v1')->group(function (): void {
    Route::middleware('throttle:60,1')->group(function (): void {
        Route::get('/lifestyle-candidates', [ExternalAgentLifestyleController::class, 'candidates']);
        Route::get('/products/{id}/lifestyle-readiness', [ExternalAgentLifestyleController::class, 'readiness'])->whereNumber('id');
        Route::get('/products', [ExternalAgentProductController::class, 'products']);
        Route::get('/products/{id}', [ExternalAgentProductController::class, 'product'])->whereNumber('id');
        Route::get('/product-drafts', [ExternalAgentProductController::class, 'drafts']);
        Route::get('/product-drafts/{id}', [ExternalAgentProductController::class, 'draft'])->whereNumber('id');
        Route::get('/purchase-orders', [ExternalAgentProcurementController::class, 'index']);
        Route::get('/purchase-orders/{id}', [ExternalAgentProcurementController::class, 'show'])->whereNumber('id');
        Route::get('/procurement/skus/{sku}', [ExternalAgentProcurementController::class, 'sku'])->where('sku', '[^/]+');
        Route::get('/stock-predictions', [ExternalAgentStockPredictionController::class, 'index']);
        Route::get('/stock-predictions/inputs', [ExternalAgentStockPredictionController::class, 'inputs']);
        Route::get('/stock-predictions/{sku}', [ExternalAgentStockPredictionController::class, 'sku'])->where('sku', '[^/]+');
    });

    // The application limiter is the operational control. This route ceiling stays
    // above a launch batch so it does not reject those submissions first.
    Route::middleware('throttle:600,1')->group(function (): void {
        Route::post('/products/{id}/lifestyle-submissions', [ExternalAgentLifestyleController::class, 'store'])->whereNumber('id');
        Route::post('/lifestyle-submissions', [ExternalAgentLifestyleController::class, 'storeBySku']);
        Route::post('/products/{id}/image-submissions', [ExternalAgentLifestyleController::class, 'storeImage'])->whereNumber('id');
        Route::post('/image-submissions', [ExternalAgentLifestyleController::class, 'storeImageBySku']);
    });
});

Route::get('/v1/products/{id}/lifestyle-sources/{imageId}', [ExternalAgentLifestyleController::class, 'download'])
    ->whereNumber(['id', 'imageId'])
    ->middleware(['throttle:60,1', 'signed:relative'])
    ->name('external-agent.lifestyle-source');

Route::get('/v1/products/{id}/gallery-images/{imageId}', [ExternalAgentLifestyleController::class, 'galleryImage'])
    ->whereNumber(['id', 'imageId'])
    ->middleware(['throttle:60,1', 'signed:relative'])
    ->name('external-agent.gallery-image');

// A procurement run downloads eight feeds and then posts its predictions. Keep
// enough authenticated request headroom for retries and closely spaced reruns.
Route::middleware(['analytics.token', 'throttle:60,1'])->prefix('analytics')->group(function (): void {
    Route::get('/engraved-bead-families.json', EngravedBeadProcurementContractController::class);
    Route::get('/engraved-bead-consumption.csv', [EngravedBeadProcurementContractController::class, 'consumption']);
    Route::get('/order-lines.csv', [ShopifyAnalyticsExportController::class, 'orderLines']);
    Route::get('/products.csv', [ShopifyAnalyticsExportController::class, 'products']);
    Route::get('/inventory-snapshots.csv', [ShopifyAnalyticsExportController::class, 'inventorySnapshots']);
    Route::get('/inventory-events.csv', [ShopifyAnalyticsExportController::class, 'inventoryEvents']);
    Route::get('/stack-components.csv', [ShopifyAnalyticsExportController::class, 'stackComponents']);
    Route::get('/product-movement.csv', [ShopifyAnalyticsExportController::class, 'productMovement']);
    Route::get('/incoming-stock.csv', [ShopifyAnalyticsExportController::class, 'incomingStock']);
    Route::post('/procurement-predictions', [ProcurementPredictionController::class, 'store']);
});
