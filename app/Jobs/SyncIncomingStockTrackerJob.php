<?php

namespace App\Jobs;

use App\Models\ProcurementSupplierReceipt;
use App\Services\GoogleSheets\IncomingStockTrackerSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SyncIncomingStockTrackerJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 4;
    public int $timeout = 600;
    public int $uniqueFor = 3600;

    public function __construct(public readonly int $receiptId)
    {
        $this->onConnection('inventory-receipts')->onQueue('inventory-receipts');
    }

    public function uniqueId(): string
    {
        return (string) $this->receiptId;
    }

    public function uniqueVia(): \Illuminate\Contracts\Cache\Repository
    {
        return Cache::store('database');
    }

    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function handle(IncomingStockTrackerSync $tracker): void
    {
        $receipt = ProcurementSupplierReceipt::find($this->receiptId);
        if (! config('google_sheets.incoming_stock_tracker_enabled')
            || ! in_array($receipt?->incoming_tracker_status, ['pending', 'retrying'], true)) {
            return;
        }

        $receipt->increment('incoming_tracker_attempts');
        try {
            $tracker->sync($receipt);
        } catch (Throwable $exception) {
            $this->recordFailure('retrying', $exception);
            throw $exception;
        }
    }

    public function failed(Throwable $exception): void
    {
        $this->recordFailure('failed', $exception);
    }

    private function recordFailure(string $status, Throwable $exception): void
    {
        ProcurementSupplierReceipt::query()->whereKey($this->receiptId)
            ->whereIn('incoming_tracker_status', ['pending', 'retrying'])
            ->update(['incoming_tracker_status' => $status, 'incoming_tracker_error' => $exception->getMessage()]);
        Log::warning('Incoming stock tracker synchronization failed.', [
            'receipt_id' => $this->receiptId, 'status' => $status, 'error' => $exception->getMessage(),
        ]);
    }
}
