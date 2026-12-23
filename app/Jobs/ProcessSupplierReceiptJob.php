<?php

namespace App\Jobs;

use App\Models\ProcurementSupplierOrderLine;
use App\Models\ProcurementSupplierReceipt;
use App\Services\GoogleSheets\ProcurementSheetSyncService;
use App\Services\Inventory\InventoryAuditContext;
use App\Services\Procurement\SupplierOrderSummaryService;
use App\Services\ProductInventorySyncService;
use App\Services\Shopify\ShopifyInventoryAdjustmentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class ProcessSupplierReceiptJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public readonly int $receiptId) { $this->onConnection('inventory-receipts')->onQueue('inventory-receipts'); }

    public function onConnection($connection)
    {
        $this->connection = 'inventory-receipts';

        return $this;
    }

    public function onQueue($queue)
    {
        $this->queue = 'inventory-receipts';

        return $this;
    }

    public function handle(ShopifyInventoryAdjustmentService $shopify, ProductInventorySyncService $inventory, SupplierOrderSummaryService $summary, ProcurementSheetSyncService $sheets): void
    {
        $receipt = ProcurementSupplierReceipt::query()->with('line.variant')->findOrFail($this->receiptId);
        if ($receipt->status !== 'succeeded') {
            if ($receipt->shopify_adjustment_started_at !== null) {
                if ($receipt->status !== 'manual_review') {
                    $receipt->update([
                        'status' => 'manual_review',
                        'error' => $receipt->error ?: 'Shopify adjustment outcome is ambiguous; automatic retry was blocked to prevent double receiving.',
                    ]);
                }

                return;
            }
            try {
                app(\App\Services\Procurement\SupplierReceivingEligibility::class)->variantForLine($receipt->line,persist:true);
                $receipt->load('line.variant.product');
                if (app(\App\Services\Procurement\SupplierReceivingEligibility::class)->isBead($receipt->line->variant)) {
                    $read=$inventory->refreshVariants(collect([$receipt->line->variant]),$receipt->created_by);
                    if(($read['failed']??0)>0) throw new \RuntimeException('The tracked 1-bead source could not be verified in Shopify. '.implode('; ',$read['failures']??[]));
                    $receipt->load('line.variant.product');
                }
                $locationId = $shopify->resolveLocationId($receipt->line->variant);
                app(\App\Services\Procurement\SupplierReceiptMutationAuthorization::class)->validate($receipt,$locationId);
            } catch (\Throwable $exception) {
                $receipt->update(['status' => 'pending', 'error' => $exception->getMessage()]);
                throw $exception;
            }
            $claimed = ProcurementSupplierReceipt::query()->whereKey($receipt->id)->whereNull('shopify_adjustment_started_at')
                ->update(['status' => 'processing', 'shopify_adjustment_started_at' => now(), 'error' => null]);
            if ($claimed !== 1) {
                return;
            }
            $receipt->refresh()->load('line.variant');
            try {
                app(\App\Services\Procurement\SupplierReceiptMutationAuthorization::class)->run($receipt,$locationId,fn()=>$shopify->increaseAvailable(
                    $receipt->line->variant,
                    $receipt->quantity_received,
                    $receipt->shopify_reference_uri,
                    $locationId,
                    new InventoryAuditContext(
                        correlationKey: $receipt->shopify_reference_uri,
                        workflow: 'supplier_receipt',
                        action: 'inventory_received',
                        actorType: $receipt->created_by ? 'user' : 'system',
                        execution: 'queue',
                        userId: $receipt->created_by ? (int) $receipt->created_by : null,
                        processName: 'Supplier receipt job',
                        explanation: 'Supplier stock received',
                        shopifyReason: 'received',
                        inventoryState: 'available',
                        delta: (int) $receipt->quantity_received,
                        productId: $receipt->line->variant?->product_id ? (int) $receipt->line->variant->product_id : null,
                        variantId: $receipt->line->variant_id ? (int) $receipt->line->variant_id : null,
                        sku: $receipt->line->sku,
                        referenceDocumentUri: $receipt->shopify_reference_uri,
                        relatedType: ProcurementSupplierReceipt::class,
                        relatedId: (int) $receipt->id,
                    ),
                ));
                $receipt->update(['status' => 'succeeded', 'shopify_adjusted_at' => now()]);
            } catch (\Throwable $e) {
                $receipt->update(['status' => 'manual_review', 'error' => $e->getMessage()]);
                throw $e;
            }
        }

        try {
            $line = $receipt->line()->with('variant')->firstOrFail();
            DB::transaction(function () use ($line, $receipt): void {
                $locked = ProcurementSupplierOrderLine::query()->lockForUpdate()->findOrFail($line->id);
                $received = (int) $locked->receipts()->where('status', 'succeeded')->sum('quantity_received');
                if ($received >= (int) $locked->quantity_ordered) {
                    $locked->update([
                        'status' => 'completed',
                        'completed_at' => now(),
                        'updated_by' => $receipt->created_by,
                    ]);
                }
            });
            $result = $inventory->refreshVariants(collect([$line->variant]), $receipt->created_by);
            if (($result['failed'] ?? 0) > 0) {
                throw new \RuntimeException(implode('; ', $result['failures'] ?? ['Shopify refresh failed.']));
            }
            $receipt->update(['inventory_after'=>$line->variant->fresh()->current_available_quantity]);
            // A receipt transfers quantity from WIP into Shopify inventory. Refresh
            // Shopify first so the recommendation never sees the WIP reduction
            // without the corresponding increase in actual inventory.
            $summary->refreshVariant(
                $line->variant->fresh(['product', 'procurementIncomingStock']),
                $receipt->created_by,
                $receipt->source.':receipt',
            );
            $sheets->publishOperational(
                array_values(array_filter([(int) $line->variant_id])),
                draftIds: array_values(array_filter([(int) $line->new_product_draft_id])),
                appendMissing: true,
            );
            $queueTracker = DB::transaction(function () use ($receipt): bool {
                $committed = ProcurementSupplierReceipt::query()->lockForUpdate()->findOrFail($receipt->id);
                $committed->fill([
                    'post_process_status' => 'completed',
                    'processed_at' => $committed->processed_at ?? now(),
                    'error' => null,
                ]);
                if (config('google_sheets.incoming_stock_tracker_enabled')) {
                    $committed->incoming_tracker_status ??= 'pending';
                }
                $committed->save();

                return config('google_sheets.incoming_stock_tracker_enabled')
                    && $committed->incoming_tracker_status === 'pending';
            });
        } catch (\Throwable $e) {
            $receipt->update(['post_process_status' => 'failed', 'error' => $e->getMessage()]);
            throw $e;
        }

        if ($queueTracker) {
            try {
                SyncIncomingStockTrackerJob::dispatch($receipt->id);
            } catch (\Throwable $exception) {
                // Keep the committed receipt pending for the scheduled catch-up.
                report($exception);
            }
        }
    }
}
