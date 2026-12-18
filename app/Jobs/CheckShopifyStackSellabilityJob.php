<?php

namespace App\Jobs;

use App\Services\InventoryPendingPushCancellation;
use App\Services\Shopify\ShopifyRateLimitException;
use App\Services\StackBundleSellabilityService;
use App\Services\StackSellabilitySlackNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;

final class CheckShopifyStackSellabilityJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 1800;

    public int $tries = 3;

    public int $uniqueFor = 21600;

    public function __construct()
    {
        $this->onConnection('inventory-reconciliation')->onQueue('inventory-reconciliation');
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('periodic-shopify-stack-sellability'))
            ->expireAfter(InventoryPendingPushCancellation::LOCK_SECONDS)->dontRelease()];
    }

    public function handle(StackBundleSellabilityService $sellability, StackSellabilitySlackNotifier $slack): void
    {
        try {
            $result = $sellability->checkPeriodically();
        } catch (ShopifyRateLimitException $exception) {
            if ($this->attempts() >= $this->tries) {
                throw $exception;
            }
            $this->release(max(60, $exception->retryAfterSeconds));

            return;
        }

        $result['source'] = 'Periodic Shopify stack sellability';
        logger()->info('Periodic Shopify stack sellability completed', $result);
        $slack->notifyIfChanged($result);
    }
}
