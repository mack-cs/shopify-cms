<?php

namespace App\Jobs;

use App\Models\ManualStockTransaction;
use App\Services\ManualStockTransactionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ProcessManualStockTransactionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $timeout = 150;

    public static int $executed = 0;

    public function __construct(public int $transactionId, public ?int $userId = null)
    {
        if (config('queue.default') !== 'sync') {
            $this->onConnection('manual-stock');
        }
    }

    public function handle(ManualStockTransactionService $service): void
    {
        self::$executed++;
        $outcome = $service->processQueuedBatch($this->transactionId, $this->userId);
        if (! ($outcome['owner'] ?? false)) {
            return;
        }
        Cache::forget('manual-stock-dispatch:'.$this->transactionId);
        if ($outcome['continue'] ?? false) {
            $service->dispatchDeduction($this->transactionId, $this->userId, (int) ($outcome['delay'] ?? 0));
        }
    }

    public function failed(?Throwable $exception): void
    {
        $record = ManualStockTransaction::query()->find($this->transactionId);
        if (! $record || ! in_array($record->status, ['queued', 'processing'], true)) {
            return;
        }
        app(ManualStockTransactionService::class)->recoverInterrupted($this->transactionId, $this->userId);
    }
}
