<?php

namespace App\Providers;

use App\Contracts\ShopifyGraphqlGateway;
use App\Models\Approval;
use App\Models\DropdownOption;
use App\Models\EngravedBeadFamily;
use App\Models\EngravedBeadOrderLine;
use App\Models\EngravedBeadSellabilityOperation;
use App\Models\Image;
use App\Models\InventoryOperationAudit;
use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\RequiredField;
use App\Models\ShopifyCollection;
use App\Models\ShopifyFulfillment;
use App\Models\ShopifyStackInventoryMovement;
use App\Models\ShopifyStackInventoryReservation;
use App\Models\ShopifyStackOrderEvent;
use App\Models\Variant;
use App\Observers\ApprovalObserver;
use App\Observers\DropdownOptionObserver;
use App\Observers\ImageObserver;
use App\Observers\NewProductDraftObserver;
use App\Observers\ProductObserver;
use App\Observers\PublicationSnapshotObserver;
use App\Observers\RequiredFieldObserver;
use App\Observers\ShopifyCollectionObserver;
use App\Observers\VariantObserver;
use App\Services\Procurement\NextEtaDateMutationAuthorization;
use App\Services\Procurement\SupplierReceiptMutationAuthorization;
use App\Services\Shopify\InventoryPipelineHealthCheck;
use App\Services\ShopifyApiClient;
use App\Services\ShopYourVibeEditing;
use App\Services\StackInventoryAuditService;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(ShopYourVibeEditing::class);
        $this->app->scoped(SupplierReceiptMutationAuthorization::class);
        $this->app->scoped(NextEtaDateMutationAuthorization::class);
        $this->app->bind(ShopifyGraphqlGateway::class, ShopifyApiClient::class);
        $this->app->scoped(StackInventoryAuditService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        foreach ([ShopifyStackOrderEvent::class, ShopifyFulfillment::class,
            ShopifyStackInventoryReservation::class, ShopifyStackInventoryMovement::class,
            InventoryOperationAudit::class, EngravedBeadFamily::class,
            EngravedBeadOrderLine::class, EngravedBeadSellabilityOperation::class] as $model) {
            $model::saved(function ($record): void {
                if (! config('inventory_monitor.enabled')) {
                    return;
                }
                // Capture this transition even if the next retry succeeds before the minute scan.
                $snapshot = clone $record;
                DB::afterCommit(function () use ($snapshot): void {
                    try {
                        app(InventoryPipelineHealthCheck::class)->recordChanged($snapshot);
                    } catch (\Throwable $error) {
                        logger()->error('Inventory record monitor failed; scheduler will rescan.', ['error' => $error->getMessage()]);
                    }
                });
            });
        }
        Queue::failing(function (JobFailed $event): void {
            try {
                app(InventoryPipelineHealthCheck::class)->exhausted(
                    $event->job->payload(), $event->job->getQueue(), $event->exception->getMessage(), $event->job->attempts(),
                );
            } catch (\Throwable $error) {
                // Scheduler also inspects failed_jobs if this callback cannot persist an incident.
                logger()->error('Inventory failure monitor callback failed.', ['error' => $error->getMessage()]);
            }
        });
        Queue::after(function (JobProcessed $event): void {
            if ($event->job->isReleased()) {
                return;
            }
            try {
                app(InventoryPipelineHealthCheck::class)->completedJob($event->job->payload(), $event->job->getQueue());
            } catch (\Throwable $error) {
                logger()->error('Inventory recovery monitor callback failed.', ['error' => $error->getMessage()]);
            }
        });
        Approval::observe(PublicationSnapshotObserver::class);
        Approval::observe(ApprovalObserver::class);
        Product::observe(ProductObserver::class);
        Variant::observe(VariantObserver::class);
        Image::observe(ImageObserver::class);
        RequiredField::observe(RequiredFieldObserver::class);
        ShopifyCollection::observe(ShopifyCollectionObserver::class);
        DropdownOption::observe(DropdownOptionObserver::class);
        NewProductDraft::observe(NewProductDraftObserver::class);
    }
}
