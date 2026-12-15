<?php

use App\Models\Import;
use App\Models\ManualStockTransaction;
use App\Models\Product;
use App\Models\Variant;

function manualStockProduct(Import $import, string $title, string $sku, int $remoteId): Product
{
    $product = Product::create(['import_id' => $import->id, 'shopify_id' => "gid://shopify/Product/{$remoteId}",
        'handle' => str($title)->slug(), 'title' => $title, 'status' => 'active']);
    Variant::create(['product_id' => $product->id, 'sku' => $sku, 'shopify_inventory_item_id' => "gid://shopify/InventoryItem/{$remoteId}",
        'sync_state' => Variant::SYNC_STATE_SYNCED, 'inventory_tracked' => true]);

    return $product;
}

function historicalTransaction(array $lines): ManualStockTransaction
{
    $transaction = ManualStockTransaction::create(['transaction_type' => 'direct_order', 'processing_mode' => ManualStockTransaction::MODE_HISTORICAL,
        'recipient_name' => 'Test recipient', 'reference_number' => 'TEST-1', 'transaction_date' => now(), 'is_historical' => true]);
    foreach ($lines as [$product, $quantity]) {
        $transaction->items()->create(['product_id' => $product->id, 'product_title' => $product->title, 'quantity' => $quantity]);
    }

    return $transaction;
}

function manualStockImport(string $filename): Import
{
    return Import::create(['filename' => $filename, 'mode' => 'overwrite', 'status' => 'ready', 'is_current' => true,
        'is_valid' => true, 'created_by' => inventoryAuthorizedUser()->id]);
}

function manualStockLive(Product $product, int $quantity = 1): ManualStockTransaction
{
    $transaction = ManualStockTransaction::create([
        'transaction_type' => 'direct_order',
        'processing_mode' => ManualStockTransaction::MODE_PROCESS,
        'recipient_name' => 'Recipient',
        'transaction_date' => now(),
    ]);
    $transaction->items()->create(['product_id' => $product->id, 'product_title' => $product->title, 'sku' => $product->variants()->value('sku'), 'quantity' => $quantity]);

    return $transaction;
}

function manualStockLevels(int $available, int $onHand, int $committed = 0): array
{
    return ['location_id' => 'gid://shopify/Location/1', 'available' => $available, 'on_hand' => $onHand, 'committed' => $committed, 'reserved' => 0];
}
