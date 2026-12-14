<?php

namespace App\Services\Procurement;

use App\Jobs\SyncNextEtaDateMetafieldJob;
use App\Models\EngravedBeadFamilyMember;
use App\Models\Product;
use App\Models\Variant;
use App\Services\EngravedBeads\EngravedBeadConfiguration;
use App\Services\ProductShopifyUpdater;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Keeps Shopify custom.next_eta_date equal to the procurement ledger.
 *
 * The merchant-owned custom definition cannot be locked against admin edits.
 * This service overwrites or deletes whatever is in Shopify whenever procurement
 * changes, and the reconcile command corrects anything that drifted.
 * Stack products and 2/3/4-bead products are left for a later phase.
 */
final class NextEtaDateSyncService
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_SYNCED = 'synced';

    public const STATUS_FAILED = 'failed';

    public const STATUS_UNMAPPED = 'unmapped';

    public function __construct(
        private readonly NextEtaDateCalculator $calculator,
        private readonly ProductShopifyUpdater $updater,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('procurement.next_eta_sync_enabled', false);
    }

    /**
     * @return array{product_id:?int,desired:?string,queued:bool,status:?string,reason:?string}
     */
    public function refreshFromVariant(Variant $variant, bool $queue = true): array
    {
        $product = $variant->relationLoaded('product')
            ? $variant->product
            : $variant->product()->first();
        if (! $product instanceof Product) {
            return [
                'product_id' => null,
                'desired' => null,
                'queued' => false,
                'status' => null,
                'reason' => 'Variant has no product.',
            ];
        }

        return $this->refreshProduct($product, $queue);
    }

    /**
     * Store the calculated date and queue a Shopify write when the flag is on.
     * Shopify is contacted only after the surrounding database transaction commits.
     *
     * @return array{product_id:int,desired:?string,queued:bool,status:?string,reason:?string}
     */
    public function refreshProduct(Product $product, bool $queue = true, bool $prepareSync = false): array
    {
        try {
            return $this->persistDesired($product, $queue, $prepareSync);
        } catch (\Throwable $exception) {
            Log::error('Next ETA date refresh failed', [
                'product_id' => $product->id,
                'error' => $exception->getMessage(),
            ]);

            return [
                'product_id' => (int) $product->id,
                'desired' => null,
                'queued' => false,
                'status' => self::STATUS_FAILED,
                'reason' => $exception->getMessage(),
            ];
        }
    }

    /**
     * @return array{status:string,skipped:bool,value:?string,error:?string,operation:?string}
     */
    public function syncProduct(
        Product $product,
        ?int $expectedVersion = null,
        bool $force = false,
        bool $readRemote = false,
        bool $hasPrefetch = false,
        ?string $prefetchedRemote = null,
    ): array {
        $product->refresh();
        if ($this->isDeferredDerivedProduct($product)) {
            return $this->skipped($product, 'Stack and multi-bead ETAs are not synchronised in this phase.');
        }

        $desired = $this->dateString($product->next_eta_date);
        $version = (int) $product->next_eta_date_desired_version;
        if ($expectedVersion !== null && $expectedVersion < $version) {
            return [
                'status' => (string) ($product->next_eta_date_sync_status ?? self::STATUS_PENDING),
                'skipped' => true,
                'value' => $desired,
                'error' => 'Stale sync job superseded by a newer procurement ETA.',
                'operation' => null,
            ];
        }

        $shopifyId = trim((string) ($product->shopify_id ?? ''));
        if ($shopifyId === '') {
            $this->remember($product, [
                'next_eta_date_sync_status' => self::STATUS_UNMAPPED,
                'next_eta_date_sync_error' => 'Product has no Shopify product ID.',
            ]);

            return [
                'status' => self::STATUS_UNMAPPED,
                'skipped' => true,
                'value' => $desired,
                'error' => 'Product has no Shopify product ID.',
                'operation' => null,
            ];
        }

        if (! $force
            && ! $readRemote
            && $product->next_eta_date_sync_status === self::STATUS_SYNCED
            && $this->dateString($product->next_eta_date_synced_value) === $desired) {
            return [
                'status' => self::STATUS_SYNCED,
                'skipped' => true,
                'value' => $desired,
                'error' => null,
                'operation' => null,
            ];
        }

        try {
            if (($readRemote || $hasPrefetch) && ! $force) {
                $remote = $hasPrefetch
                    ? $prefetchedRemote
                    : $this->updater->readNextEtaDateMetafield($shopifyId);
                if ($remote === $desired) {
                    $this->markSynced($product, $desired, $expectedVersion);

                    return [
                        'status' => self::STATUS_SYNCED,
                        'skipped' => true,
                        'value' => $desired,
                        'error' => null,
                        'operation' => null,
                    ];
                }
            }

            $operation = $desired === null ? 'delete' : 'set';
            if ($desired === null) {
                $this->updater->deleteNextEtaDateMetafield($product);
            } else {
                $this->updater->setNextEtaDateMetafield($product, $desired);
            }

            $product->refresh();
            if ($expectedVersion !== null && (int) $product->next_eta_date_desired_version > $expectedVersion) {
                return [
                    'status' => self::STATUS_PENDING,
                    'skipped' => true,
                    'value' => $desired,
                    'error' => 'Shopify write succeeded but a newer procurement ETA arrived; leaving sync pending.',
                    'operation' => $operation,
                ];
            }

            $this->markSynced($product, $desired, $expectedVersion);

            return [
                'status' => self::STATUS_SYNCED,
                'skipped' => false,
                'value' => $desired,
                'error' => null,
                'operation' => $operation,
            ];
        } catch (\Throwable $exception) {
            $message = trim($exception->getMessage());
            $this->remember($product, [
                'next_eta_date_sync_status' => self::STATUS_FAILED,
                'next_eta_date_sync_error' => mb_substr($message !== '' ? $message : class_basename($exception), 0, 4000),
            ]);

            Log::error('Next ETA date metafield sync failed', [
                'product_id' => $product->id,
                'shopify_id' => $shopifyId,
                'desired' => $desired,
                'version' => $version,
                'error' => $message,
            ]);

            return [
                'status' => self::STATUS_FAILED,
                'skipped' => false,
                'value' => $desired,
                'error' => $message,
                'operation' => null,
            ];
        }
    }

    /**
     * @return array{
     *   examined:int,
     *   in_scope:int,
     *   out_of_scope:int,
     *   would_update:int,
     *   updated:int,
     *   cleared:int,
     *   skipped:int,
     *   unmapped:int,
     *   failed:int,
     *   mismatches:array<int,array{product_id:int,sku:string,remote:?string,calculated:?string,action:string}>
     * }
     */
    public function reconcile(bool $dryRun = true, ?int $limit = null, ?int $productId = null, bool $force = false, bool $includeCatalog = false): array
    {
        $summary = [
            'examined' => 0,
            'in_scope' => 0,
            'out_of_scope' => 0,
            'would_update' => 0,
            'updated' => 0,
            'cleared' => 0,
            'skipped' => 0,
            'unmapped' => 0,
            'failed' => 0,
            'mismatches' => [],
        ];

        $query = Product::query()->orderBy('id');
        if ($includeCatalog) {
            $query->whereNotNull('shopify_id')->where('shopify_id', '!=', '');
        } else {
            $query->where(function ($candidate): void {
                $candidate->whereHas('allVariants.supplierOrderLines')
                    ->orWhereNotNull('next_eta_date')
                    ->orWhereNotNull('next_eta_date_sync_status');
            });
        }
        if ($productId !== null) {
            $query->whereKey($productId);
        }
        if ($limit !== null && $limit > 0) {
            $query->limit($limit);
        }

        $prefetched = null;
        if ($includeCatalog) {
            $ids = (clone $query)->pluck('shopify_id')
                ->map(fn (mixed $id): string => trim((string) $id))
                ->filter(fn (string $id): bool => $id !== '')
                ->values()
                ->all();
            $prefetched = $this->updater->readNextEtaDates($ids);
        }

        foreach ($query->cursor() as $product) {
            $summary['examined']++;
            if ($this->isDeferredDerivedProduct($product)) {
                $summary['out_of_scope']++;

                continue;
            }

            $summary['in_scope']++;
            $this->refreshProduct($product, queue: false, prepareSync: ! $dryRun);
            $product->refresh();
            $desired = $this->dateString($product->next_eta_date);
            $shopifyId = trim((string) ($product->shopify_id ?? ''));
            if ($shopifyId === '') {
                $summary['unmapped']++;

                continue;
            }

            if ($dryRun) {
                try {
                    if (is_array($prefetched)) {
                        if (! array_key_exists($shopifyId, $prefetched)) {
                            throw new \RuntimeException('Shopify product was not returned.');
                        }
                        $remote = $prefetched[$shopifyId];
                    } else {
                        $remote = $this->updater->readNextEtaDateMetafield($shopifyId);
                    }
                } catch (\Throwable $exception) {
                    $summary['failed']++;
                    $summary['mismatches'][] = [
                        'product_id' => (int) $product->id,
                        'sku' => $this->skuFor($product),
                        'remote' => null,
                        'calculated' => $desired,
                        'action' => 'read-failed: '.$exception->getMessage(),
                    ];

                    continue;
                }

                if ($remote === $desired && ! $force) {
                    $summary['skipped']++;

                    continue;
                }

                $summary['would_update']++;
                $summary['mismatches'][] = [
                    'product_id' => (int) $product->id,
                    'sku' => $this->skuFor($product),
                    'remote' => $remote,
                    'calculated' => $desired,
                    'action' => $desired === null ? 'clear' : 'set',
                ];

                continue;
            }

            if (is_array($prefetched) && ! array_key_exists($shopifyId, $prefetched)) {
                $summary['failed']++;
                $summary['mismatches'][] = [
                    'product_id' => (int) $product->id,
                    'sku' => $this->skuFor($product),
                    'remote' => null,
                    'calculated' => $desired,
                    'action' => 'read-failed: Shopify product was not returned.',
                ];

                continue;
            }

            $result = $this->syncProduct(
                $product,
                (int) $product->next_eta_date_desired_version,
                $force,
                readRemote: ! is_array($prefetched),
                hasPrefetch: is_array($prefetched),
                prefetchedRemote: is_array($prefetched) ? $prefetched[$shopifyId] : null,
            );
            if ($result['status'] === self::STATUS_SYNCED && ! $result['skipped']) {
                $summary['updated']++;
                if ($result['operation'] === 'delete') {
                    $summary['cleared']++;
                }
            } elseif ($result['status'] === self::STATUS_UNMAPPED) {
                $summary['unmapped']++;
            } elseif ($result['status'] === self::STATUS_FAILED) {
                $summary['failed']++;
                $summary['mismatches'][] = [
                    'product_id' => (int) $product->id,
                    'sku' => $this->skuFor($product),
                    'remote' => null,
                    'calculated' => $desired,
                    'action' => 'failed: '.($result['error'] ?? ''),
                ];
            } else {
                $summary['skipped']++;
            }
        }

        return $summary;
    }

    /**
     * @return array{queued:int,synced:int,failed:int}
     */
    public function retryPending(bool $queue = true, ?int $limit = null): array
    {
        $query = Product::query()
            ->whereIn('next_eta_date_sync_status', [self::STATUS_PENDING, self::STATUS_FAILED])
            ->orderBy('id');
        if ($limit !== null && $limit > 0) {
            $query->limit($limit);
        }

        $queued = 0;
        $synced = 0;
        $failed = 0;
        foreach ($query->cursor() as $product) {
            if ($this->isDeferredDerivedProduct($product)) {
                continue;
            }
            if ($queue) {
                $this->remember($product, [
                    'next_eta_date_sync_status' => self::STATUS_PENDING,
                    'next_eta_date_sync_error' => null,
                ]);
                $this->dispatchSync((int) $product->id, (int) $product->fresh()->next_eta_date_desired_version);
                $queued++;

                continue;
            }

            $result = $this->syncProduct($product, (int) $product->next_eta_date_desired_version);
            if ($result['status'] === self::STATUS_SYNCED) {
                $synced++;
            } elseif ($result['status'] === self::STATUS_FAILED) {
                $failed++;
            }
        }

        return ['queued' => $queued, 'synced' => $synced, 'failed' => $failed];
    }

    public function isDeferredDerivedProduct(Product $product): bool
    {
        if ($product->isStackProduct()) {
            return true;
        }

        $beads = EngravedBeadConfiguration::fromProduct($product)->beads();
        if (in_array($beads, [2, 3, 4], true)) {
            return true;
        }

        $identities = [];
        if (filled($product->shopify_id)) {
            $identities[] = (string) $product->shopify_id;
        }
        $product->loadMissing('allVariants');
        foreach ($product->allVariants as $variant) {
            if (! $variant instanceof Variant) {
                continue;
            }
            if (filled($variant->shopify_id)) {
                $identities[] = (string) $variant->shopify_id;
            }
            if (filled($variant->shopify_inventory_item_id)) {
                $identities[] = (string) $variant->shopify_inventory_item_id;
            }
        }
        $identities = array_values(array_unique($identities));
        if ($identities === []) {
            return false;
        }

        return EngravedBeadFamilyMember::query()
            ->whereIn('required_beads', [2, 3, 4])
            ->where(function ($query) use ($identities): void {
                $query->whereIn('shopify_product_id', $identities)
                    ->orWhereIn('shopify_variant_id', $identities)
                    ->orWhereIn('shopify_inventory_item_id', $identities);
            })
            ->exists();
    }

    public function dateString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        $value = trim((string) $value);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * @return array{product_id:int,desired:?string,queued:bool,status:?string,reason:?string}
     */
    private function persistDesired(Product $product, bool $queue, bool $prepareSync): array
    {
        $queued = false;
        $reason = null;

        DB::transaction(function () use ($product, $queue, $prepareSync, &$queued, &$reason): void {
            /** @var Product $locked */
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            if ($this->isDeferredDerivedProduct($locked)) {
                $reason = 'Stack and multi-bead ETAs are not synchronised in this phase.';
                $product->refresh();

                return;
            }

            $desired = $this->calculator->forProduct($locked);
            $previous = $this->dateString($locked->next_eta_date);
            $updates = [];
            if ($previous !== $desired) {
                $updates['next_eta_date'] = $desired;
                $updates['next_eta_date_desired_version'] = (int) $locked->next_eta_date_desired_version + 1;
                $updates['next_eta_date_source_changed_at'] = now();
            }

            $shopifyId = trim((string) ($locked->shopify_id ?? ''));
            if ($shopifyId === '') {
                $updates['next_eta_date_sync_status'] = self::STATUS_UNMAPPED;
                $updates['next_eta_date_sync_error'] = 'Product has no Shopify product ID.';
                $this->remember($locked, $updates);
                $reason = 'Product has no Shopify product ID.';
                $product->refresh();

                return;
            }

            $version = (int) ($updates['next_eta_date_desired_version'] ?? $locked->next_eta_date_desired_version);
            $needsWrite = $this->needsShopifyWrite($locked, $desired, $previous);
            $mayQueue = $this->enabled() && $needsWrite && ($queue || $prepareSync);
            if ($mayQueue) {
                $updates['next_eta_date_sync_status'] = self::STATUS_PENDING;
                $updates['next_eta_date_sync_error'] = null;
            }

            if ($updates !== []) {
                $this->remember($locked, $updates);
            }
            $product->refresh();

            if ($this->enabled() && $queue && $needsWrite) {
                $productId = (int) $locked->id;
                DB::afterCommit(function () use ($productId, $version): void {
                    $this->dispatchSync($productId, $version);
                });
                $queued = true;
            }
        });

        $product->refresh();

        return [
            'product_id' => (int) $product->id,
            'desired' => $this->dateString($product->next_eta_date),
            'queued' => $queued,
            'status' => $product->next_eta_date_sync_status,
            'reason' => $reason,
        ];
    }

    private function needsShopifyWrite(Product $product, ?string $desired, ?string $previousDesired): bool
    {
        $synced = $this->dateString($product->next_eta_date_synced_value);
        if ($product->next_eta_date_sync_status === self::STATUS_SYNCED && $synced === $desired && $previousDesired === $desired) {
            return false;
        }
        if ($product->next_eta_date_sync_status === self::STATUS_PENDING && $previousDesired === $desired) {
            return false;
        }
        if ($desired === null
            && $synced === null
            && $previousDesired === null
            && $product->next_eta_date_sync_status !== self::STATUS_FAILED
            && (int) $product->next_eta_date_desired_version === 0) {
            return false;
        }

        return true;
    }

    /** @param array<string, mixed> $attributes */
    private function remember(Product $product, array $attributes): void
    {
        if ($attributes === []) {
            return;
        }

        Product::withoutEvents(function () use ($product, $attributes): void {
            $product->forceFill($attributes)->save();
        });
    }

    private function markSynced(Product $product, ?string $desired, ?int $expectedVersion): void
    {
        $product->refresh();
        if ($expectedVersion !== null && (int) $product->next_eta_date_desired_version > $expectedVersion) {
            return;
        }

        $this->remember($product, [
            'next_eta_date_sync_status' => self::STATUS_SYNCED,
            'next_eta_date_synced_value' => $desired,
            'next_eta_date_synced_at' => now(),
            'next_eta_date_sync_error' => null,
        ]);
    }

    private function dispatchSync(int $productId, int $version): void
    {
        try {
            dispatch(
                (new SyncNextEtaDateMetafieldJob($productId, $version))
                    ->onConnection((string) config('procurement.queue_connection', 'database'))
                    ->onQueue((string) config('procurement.queue', 'procurement'))
            );
        } catch (\Throwable $exception) {
            Log::error('Next ETA date sync could not be queued', [
                'product_id' => $productId,
                'version' => $version,
                'error' => $exception->getMessage(),
            ]);
            $product = Product::query()->find($productId);
            if ($product instanceof Product) {
                $this->remember($product, [
                    'next_eta_date_sync_status' => self::STATUS_FAILED,
                    'next_eta_date_sync_error' => mb_substr($exception->getMessage(), 0, 4000),
                ]);
            }
        }
    }

    /** @return array{status:string,skipped:bool,value:?string,error:?string,operation:?string} */
    private function skipped(Product $product, string $reason): array
    {
        return [
            'status' => (string) ($product->next_eta_date_sync_status ?? self::STATUS_SYNCED),
            'skipped' => true,
            'value' => $this->dateString($product->next_eta_date),
            'error' => $reason,
            'operation' => null,
        ];
    }

    private function skuFor(Product $product): string
    {
        $product->loadMissing('variants');
        $sku = $product->variants->first()?->sku;

        return strtoupper(trim((string) $sku));
    }
}
