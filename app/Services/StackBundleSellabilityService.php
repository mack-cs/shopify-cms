<?php

namespace App\Services;

use App\Filament\Resources\ProductResource;
use App\Models\ChangeLog;
use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\ProductInventorySnapshot;
use App\Models\Variant;
use App\Services\Shopify\ShopifyRateLimitException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

final class StackBundleSellabilityService
{
    public function __construct(
        private readonly ProductSellabilityService $sellabilityService,
        private readonly ProductInventoryHistoryRecorder $historyRecorder,
        private readonly ProductInventorySyncService $inventorySyncService,
    ) {}

    /** @return array<int, array{product_id:int, sku:?string, handle:?string}> */
    public function activeStacksWithoutComponentConfiguration(): array
    {
        $missing = [];
        foreach (Product::where('is_bundle', true)->where('status', 'active')->with('variants')->lazyById() as $product) {
            $variant = $this->primaryVariant($product);
            try {
                if ($variant && NewProductDraft::configuredStackMatching($variant)) {
                    continue;
                }
            } catch (\RuntimeException $exception) {
                logger()->warning('Ambiguous stack inventory configuration', [
                    'product_id' => $product->id, 'error' => $exception->getMessage(),
                ]);

                continue;
            }
            $missing[] = ['product_id' => $product->id, 'sku' => $variant?->sku, 'handle' => $product->handle];
        }

        return $missing;
    }

    /**
     * @return array<string, mixed>
     */
    public function enforce(?int $userId = null, bool $dryRun = false, array $options = []): array
    {
        $testOnly = (bool) ($options['test_only'] ?? false);
        $testToken = strtolower(trim((string) ($options['test_token'] ?? 'test')));
        $testToken = $testToken !== '' ? $testToken : 'test';
        $requireTestComponents = (bool) ($options['require_test_components'] ?? false);
        $refreshComponents = (bool) ($options['refresh_components'] ?? false);
        $verifyShopifyStack = (bool) ($options['verify_shopify_stack'] ?? false);
        $source = $options['source'] ?? null;
        $refreshedComponentProductIds = [];
        $result = $this->emptyResult($dryRun);

        NewProductDraft::query()
            ->whereNotNull('bundle_product_ids')
            ->orderBy('id')
            ->chunkById(100, function ($drafts) use (
                &$result,
                &$refreshedComponentProductIds,
                $userId,
                $dryRun,
                $testOnly,
                $testToken,
                $requireTestComponents,
                $refreshComponents,
                $verifyShopifyStack,
                $source,
            ): void {
                foreach ($drafts as $draft) {
                    if (! $draft instanceof NewProductDraft) {
                        continue;
                    }

                    $this->mergeResult($result, $this->enforceDraftWithLock(
                        $draft,
                        $userId,
                        $dryRun,
                        $testOnly,
                        $testToken,
                        $requireTestComponents,
                        $refreshComponents,
                        $refreshedComponentProductIds,
                        $verifyShopifyStack,
                        $source,
                    ));
                }
            });

        return $result;
    }

    public function checkPeriodically(): array
    {
        $drafts = NewProductDraft::whereNotNull('bundle_product_ids')->get()
            ->filter(fn (NewProductDraft $draft): bool => $draft->configuredStackComponentQuantities() !== []);
        $stacks = $drafts->mapWithKeys(function (NewProductDraft $draft): array {
            $product = $this->findProductForDraft($draft);
            $variant = $product ? $this->primaryVariant($product) : null;

            return $variant ? [$draft->id => $variant->setRelation('product', $product)] : [];
        });
        $stackStock = $this->observePeriodicInventory($stacks, true);
        $activeDrafts = $drafts->filter(function (NewProductDraft $draft) use ($stacks, $stackStock): bool {
            $shopifyId = $stacks->get($draft->id)?->shopify_id;

            return ($stackStock[$shopifyId ?? '']['product_status'] ?? null) === 'ACTIVE';
        });
        $components = $this->loadComponents($activeDrafts->flatMap(
            fn (NewProductDraft $draft): array => array_keys($draft->configuredStackComponentQuantities())
        )->unique()->all());
        $componentVariants = $components->map(function (Product $component): ?Variant {
            return $this->primaryVariant($component)?->setRelation('product', $component);
        });

        $componentStock = $stackStock + $this->observePeriodicInventory(
            $componentVariants->reject(fn (?Variant $variant): bool => isset($stackStock[$variant?->shopify_id ?? ''])),
            false,
        );
        $candidates = [];
        $active = $incomplete = 0;
        foreach ($drafts as $draft) {
            $variant = $stacks->get($draft->id);
            $observed = $stackStock[$variant?->shopify_id ?? ''] ?? null;
            if ($observed === null) {
                $incomplete++;

                continue;
            }
            if (strtoupper($observed['product_status']) !== 'ACTIVE') {
                continue;
            }

            $active++;
            $shouldTrack = false;
            foreach ($draft->configuredStackComponentQuantities() as $componentId => $required) {
                $stock = $componentStock[$componentVariants->get($componentId)?->shopify_id ?? ''] ?? null;
                if ($stock === null) {
                    $incomplete++;

                    continue 2;
                }
                $shouldTrack = $shouldTrack || ! $this->componentHasRequiredInventory(
                    $stock['product_status'], $stock['tracked'], $stock['available_quantity'], $required,
                );
            }

            if (! $this->matchesExpectedInventory($observed, $shouldTrack)
                || $variant->inventory_local_dirty || filled($variant->inventory_sync_error)
                || $variant->inventory_tracked !== $observed['tracked']
                || Cache::has('stack-sellability:availability-alert:'.$variant->id)) {
                $candidates[] = $draft->id;
            }
        }

        // Batched observations identify candidates. Writes still require fresh reads under the existing locks.
        return $this->enforceForAffectedStacks($candidates, options: [
            'refresh_components' => true,
            'verify_shopify_stack' => true,
            'source' => 'periodic-shopify-stack-sellability',
        ]) + [
            'configured_stacks' => $drafts->count(),
            'active_stacks_observed' => $active,
            'incomplete_stack_observations' => $incomplete,
        ];
    }

    private function observePeriodicInventory(Collection $variants, bool $includeLocations): array
    {
        $observations = [];
        $batches = $variants->filter(fn (?Variant $variant): bool => str_starts_with((string) $variant?->shopify_id, 'gid://shopify/ProductVariant/'))
            ->keyBy('shopify_id')->chunk($includeLocations ? 10 : 50);
        foreach ($batches as $batch) {
            try {
                $observations += $this->inventorySyncService->observeStackInventoryBatch($batch, $includeLocations);
            } catch (ShopifyRateLimitException $exception) {
                throw $exception;
            } catch (\RuntimeException $exception) {
                logger()->warning('Shopify stack inventory batch could not be read', [
                    'variant_count' => $batch->count(), 'error' => $exception->getMessage(),
                ]);
            }
        }

        return $observations;
    }

    /**
     * @return array<string, mixed>
     */
    public function enforceForInventoryItem(string $inventoryItemId, ?int $userId = null, array $options = []): array
    {
        $dryRun = (bool) ($options['dry_run'] ?? false);
        $result = $this->emptyResult($dryRun);
        $inventoryItemId = trim($inventoryItemId);

        if ($inventoryItemId === '') {
            $result['missing_inventory_item_variant']++;

            return $result;
        }

        $variant = Variant::query()
            ->with('product.variants')
            ->whereIn('shopify_inventory_item_id', $this->inventoryItemCandidates($inventoryItemId))
            ->orderBy('id')
            ->first();

        if (! $variant instanceof Variant || ! $variant->product instanceof Product) {
            $result['missing_inventory_item_variant']++;

            return $result;
        }

        $component = $variant->product;
        $result['component'] = $this->componentPayload($component);

        if ($this->isStackProduct($component)) {
            $result['skipped_stack_product_webhook']++;

            return $result;
        }

        $draftIds = NewProductDraft::query()
            ->whereJsonContains('bundle_product_ids', (int) $component->id)
            ->orWhereJsonContains('bundle_product_ids', (string) $component->id)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $summary = $this->enforceForAffectedStacks($draftIds, $userId, array_merge([
            'dry_run' => $dryRun,
            'refresh_components' => true,
            'verify_shopify_stack' => true,
            'source' => 'inventory_levels/update',
        ], $options));

        $summary['component'] = $result['component'];

        return $summary;
    }

    /**
     * @return array<string, mixed>
     */
    public function enforceForProductUpdate(?string $shopifyProductId = null, ?string $handle = null, ?int $userId = null, array $options = []): array
    {
        $dryRun = (bool) ($options['dry_run'] ?? false);
        $result = $this->emptyResult($dryRun);
        $shopifyProductId = trim((string) ($shopifyProductId ?? ''));
        $handle = trim((string) ($handle ?? ''));

        if ($shopifyProductId === '' && $handle === '') {
            $result['missing_product_update_product']++;

            return $result;
        }

        $product = $this->findProductForShopifyReference($shopifyProductId, $handle);
        if (! $product instanceof Product) {
            $result['missing_product_update_product']++;

            return $result;
        }

        $result['component'] = $this->componentPayload($product);

        if (! $dryRun && (bool) ($options['refresh_product'] ?? true)) {
            $refresh = $this->inventorySyncService->refreshProduct($product, $userId);
            $result['shopify_component_refreshes'] += (int) ($refresh['refreshed'] ?? 0);
            $result['shopify_component_refresh_failures'] += (int) ($refresh['failed'] ?? 0);

            if ((int) ($refresh['failed'] ?? 0) > 0) {
                return $result;
            }

            $product = $product->fresh(['variants']) ?? $product;
            $result['component'] = $this->componentPayload($product);
        }

        $draftIds = NewProductDraft::query()
            ->whereJsonContains('bundle_product_ids', (int) $product->id)
            ->orWhereJsonContains('bundle_product_ids', (string) $product->id)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $summary = $this->enforceForAffectedStacks($draftIds, $userId, array_merge([
            'dry_run' => $dryRun,
            'refresh_components' => true,
            'verify_shopify_stack' => true,
            'source' => 'products/update',
        ], $options));

        $summary['component'] = $result['component'];
        $summary['shopify_component_refreshes'] += $result['shopify_component_refreshes'];
        $summary['shopify_component_refresh_failures'] += $result['shopify_component_refresh_failures'];
        $summary['missing_product_update_product'] += $result['missing_product_update_product'];

        return $summary;
    }

    /**
     * @param  iterable<int, int>  $draftIds
     * @return array<string, mixed>
     */
    public function enforceForAffectedStacks(iterable $draftIds, ?int $userId = null, array $options = []): array
    {
        $dryRun = (bool) ($options['dry_run'] ?? false);
        $testOnly = (bool) ($options['test_only'] ?? false);
        $testToken = strtolower(trim((string) ($options['test_token'] ?? 'test')));
        $testToken = $testToken !== '' ? $testToken : 'test';
        $requireTestComponents = (bool) ($options['require_test_components'] ?? false);
        $refreshComponents = (bool) ($options['refresh_components'] ?? false);
        $refreshedComponentProductIds = [];
        $result = $this->emptyResult($dryRun);

        $ids = collect($draftIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return $result;
        }

        $drafts = NewProductDraft::query()
            ->whereIn('id', $ids->all())
            ->whereNotNull('bundle_product_ids')
            ->orderBy('id')
            ->get();

        $result['affected_stacks'] = $drafts->count();

        foreach ($drafts as $draft) {
            if (! $draft instanceof NewProductDraft) {
                continue;
            }

            $this->mergeResult($result, $this->enforceDraftWithLock(
                $draft,
                $userId,
                $dryRun,
                $testOnly,
                $testToken,
                $requireTestComponents,
                $refreshComponents,
                $refreshedComponentProductIds,
                (bool) ($options['verify_shopify_stack'] ?? false),
                $options['source'] ?? null,
            ));
        }

        return $result;
    }

    /**
     * @param  array<int, bool>  $refreshedComponentProductIds
     * @return array<string, mixed>
     */
    private function enforceDraftWithLock(
        NewProductDraft $draft,
        ?int $userId,
        bool $dryRun,
        bool $testOnly,
        string $testToken,
        bool $requireTestComponents,
        bool $refreshComponents,
        array &$refreshedComponentProductIds,
        bool $verifyShopifyStack = false,
        ?string $source = null,
    ): array {
        if ($dryRun) {
            return $this->enforceDraft(
                $draft,
                $userId,
                $dryRun,
                $testOnly,
                $testToken,
                $requireTestComponents,
                $refreshComponents,
                $refreshedComponentProductIds,
            );
        }

        $lock = Cache::lock('stack-sellability:draft:'.$draft->id, InventoryPendingPushCancellation::LOCK_SECONDS);

        if (! $lock->get()) {
            $result = $this->emptyResult($dryRun);
            $result['skipped_locked_stacks']++;

            return $result;
        }

        try {
            $draft = $draft->fresh();
            if (! $draft) {
                return $this->emptyResult($dryRun);
            }

            return $this->enforceDraft(
                $draft,
                $userId,
                $dryRun,
                $testOnly,
                $testToken,
                $requireTestComponents,
                $refreshComponents,
                $refreshedComponentProductIds,
                $verifyShopifyStack,
                $source,
            );
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<int, bool>  $refreshedComponentProductIds
     * @return array<string, mixed>
     */
    private function enforceDraft(
        NewProductDraft $draft,
        ?int $userId,
        bool $dryRun,
        bool $testOnly,
        string $testToken,
        bool $requireTestComponents,
        bool $refreshComponents,
        array &$refreshedComponentProductIds,
        bool $verifyShopifyStack = false,
        ?string $source = null,
    ): array {
        $result = $this->emptyResult($dryRun);
        $result['checked']++;

        if ($testOnly && ! $this->isTestDraft($draft, $testToken)) {
            $result['skipped_non_test_stack']++;

            return $result;
        }

        $componentIds = $this->normalizeProductIds($draft->bundle_product_ids);
        if ($componentIds === []) {
            return $result;
        }

        $result['with_associations']++;
        $components = $this->loadComponents($componentIds);
        $missingComponentCount = count($componentIds) - $components->count();

        if ($missingComponentCount > 0) {
            $result['missing_components'] += $missingComponentCount;
            $result['shopify_refresh_failed_stacks']++;

            return $result;
        }

        if ($testOnly && $requireTestComponents) {
            $nonTestComponents = $components
                ->filter(fn (Product $product): bool => ! $this->isTestProduct($product, $testToken))
                ->count();

            if ($missingComponentCount > 0 || $nonTestComponents > 0) {
                $result['skipped_non_test_components'] += $missingComponentCount + $nonTestComponents;

                return $result;
            }
        }

        if ($refreshComponents && ! $dryRun) {
            if ($verifyShopifyStack) {
                $refreshedComponentProductIds = [];
            }
            $refresh = $this->refreshComponentsFromShopify($componentIds, $refreshedComponentProductIds, $userId);
            $result['shopify_component_refreshes'] += $refresh['refreshed'];
            $result['shopify_component_refresh_failures'] += $refresh['failed'];

            if ($refresh['failed'] > 0) {
                $result['shopify_refresh_failed_stacks']++;

                return $result;
            }

            $components = $this->loadComponents($componentIds);
            if ($components->count() !== count($componentIds)) {
                $result['missing_components'] += count($componentIds) - $components->count();
                $result['shopify_refresh_failed_stacks']++;

                return $result;
            }
        }

        foreach ($components as $component) {
            $variant = $this->primaryVariant($component);
            if (! $variant || $variant->inventory_tracked === null
                || ($verifyShopifyStack && $variant->inventory_local_dirty)
                || ($variant->inventory_tracked && $variant->inventory_qty === null)
                || str_starts_with((string) $variant->inventory_sync_error, 'Incomplete Shopify inventory read')) {
                $result['shopify_refresh_failed_stacks']++;

                return $result;
            }
        }

        $componentIssue = $this->firstComponentIssue($components, $draft);

        if ($componentIssue === null) {
            $result['all_components_sellable']++;
        }

        if ($verifyShopifyStack && ! $dryRun) {
            return $this->reconcileShopifyStack($draft, $components, $componentIssue, $userId, $result, $source);
        }

        return $componentIssue === null
            ? $this->restoreSellable($draft, $userId, $dryRun, $result)
            : $this->forceUnsellableForIssue($draft, $componentIssue, $userId, $dryRun, $result);
    }

    private function reconcileShopifyStack(
        NewProductDraft $draft,
        Collection $components,
        ?array $componentIssue,
        ?int $userId,
        array $result,
        ?string $source,
    ): array {
        $product = $this->findProductForDraft($draft);
        $variant = $product ? $this->primaryVariant($product) : null;
        if (! $variant || blank($variant->shopify_id)) {
            $result['missing_stack_product']++;

            return $result;
        }

        $lock = Cache::lock(InventoryPendingPushCancellation::lockKey($variant->id), InventoryPendingPushCancellation::LOCK_SECONDS);
        if (! $lock->get()) {
            $result['skipped_locked_stacks']++;

            return $result;
        }

        $shouldTrack = $componentIssue !== null;
        $before = $after = null;
        $error = null;
        $action = 'none';
        $recovery = 'none';
        $outcome = 'Correction could not be verified';
        $ownsInventory = false;
        $cmsBefore = [];
        try {
            $variant->refresh();
            $cmsBefore = $variant->only(['inventory_tracked', 'inventory_qty', 'inventory_local_dirty', 'inventory_sync_error']);
            if (NewProductDraft::configuredStackMatching($variant)?->id !== $draft->id) {
                throw new \RuntimeException('The configured stack could not be matched to a unique Shopify product.');
            }
            $before = $this->inventorySyncService->observeVariantInventory($product, $variant, includeLocationAvailability: true);
            if (blank($before['product_status'])) {
                throw new \RuntimeException('Shopify did not return the stack product status.');
            }
            if (strtoupper((string) $before['product_status']) !== 'ACTIVE') {
                return $result;
            }

            $after = $before;
            $matches = $this->matchesExpectedInventory($before, $shouldTrack);
            $intents = app(InventoryWriteIntents::class);
            if ($variant->inventory_local_dirty
                && ! in_array($variant->inventory_sync_batch_id, [
                    'stack_sellability_pending', 'stack_sellability_live_pending', 'stack_sellability_live',
                ], true)) {
                $outcome = 'Manual intervention required for another pending inventory operation';
                throw new \RuntimeException($outcome);
            }
            $recovery = $intents->recoverStackInventory($variant, $before['tracked'],
                $this->matchesExpectedInventory($before, $before['tracked']), $matches);
            if ($recovery === 'manual_review') {
                $outcome = 'Manual intervention required for an unclassified inventory write';
                throw new \RuntimeException($outcome);
            }
            $ownsInventory = true;
            if ($recovery === 'awaiting_recovery') {
                $outcome = 'Awaiting safe automatic recovery';
                throw new \RuntimeException($outcome);
            }

            if (! $matches) {
                $action = 'reconcile_shopify_inventory';
                $variant->forceFill([
                    'inventory_local_dirty' => true,
                    'inventory_sync_batch_id' => 'stack_sellability_live_pending',
                    'inventory_write_version' => (int) $variant->inventory_write_version + 1,
                ])->saveQuietly();
                $after = null;
                $sync = $this->inventorySyncService->syncVariants(collect([$variant]), $userId, 'stack_sellability_live', $shouldTrack);
                $after = $this->inventorySyncService->observeVariantInventory($product, $variant, includeLocationAvailability: true);
                if (! $this->matchesExpectedInventory($after, $shouldTrack)) {
                    if ($intents->uncertainOutcome($variant)) {
                        $outcome = 'Awaiting safe automatic recovery';
                    }
                    throw new \RuntimeException(implode(' ', $sync['failures'] ?? []) ?: 'Shopify inventory still differs from the expected state.');
                }
                $recovery = $intents->recoverStackInventory($variant, $after['tracked'], true, true);
                $result[$shouldTrack ? 'forced_unsellable' : 'restored_sellable']++;
                $result['changes'][] = [
                    'action' => $shouldTrack ? 'disabled' : 'restored',
                    'stack' => $this->stackPayload($draft, $product),
                    'component' => $componentIssue,
                    'variant_id' => $variant->id,
                    'shopify_verified' => true,
                ];
            } else {
                $result[$shouldTrack ? 'already_unsellable' : 'already_sellable']++;
            }

            $outcome = $matches ? 'Expected state verified in Shopify' : 'Corrected and verified in Shopify';

            if ($shouldTrack) {
                $this->forceDraftUnsellable($draft);
            } else {
                $this->restoreDraftSellable($draft);
            }
        } catch (\Exception $exception) {
            $error = $exception->getMessage();
            $result['shopify_stack_verification_failures']++;
            if ($ownsInventory && app(InventoryWriteIntents::class)->uncertainOutcome($variant)) {
                $outcome = 'Awaiting safe automatic recovery';
            }
        } finally {
            try {
                $verifiedLocalChange = false;
                if ($ownsInventory) {
                    $observed = $after ?? $before;
                    $verifiedLocalChange = $this->storeObservedStackInventory($variant, $observed, $error);
                    if ($error !== null) {
                        $component = $components->first(fn (Product $component): bool => filled($this->primaryVariant($component)?->shopify_inventory_item_id));
                        if ($component) {
                            app(InventoryLevelReconciliation::class)->ensurePending($this->primaryVariant($component)->shopify_inventory_item_id);
                        }
                    }
                }
                $audit = ($before ?? []) + [
                    'components_ready' => ! $shouldTrack,
                    'blocking_component' => $componentIssue,
                    'action' => $action,
                    'expected_tracked' => $shouldTrack,
                    'after' => $after,
                    'error' => $error,
                    'recovery' => $recovery,
                    'outcome' => $outcome,
                    'cms_before' => $cmsBefore,
                    'source' => $source,
                ];
                $errorKey = 'stack-sellability:last-recorded-error:'.$variant->id;
                $newError = $error !== null && Cache::get($errorKey) !== $error;
                if ($action !== 'none' || $verifiedLocalChange || $newError || in_array($recovery, ['confirmed', 'superseded'], true)) {
                    ChangeLog::create([
                        'import_id' => $product->import_id,
                        'product_id' => $product->id,
                        'changed_by' => $userId,
                        'model_type' => Variant::class,
                        'model_id' => $variant->id,
                        'field' => 'shopify_stack_inventory_check',
                        'new_value' => json_encode($audit, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                    ]);
                }
                if ($error !== null) {
                    Cache::put($errorKey, $error, now()->addDay());
                    logger()->warning('Shopify stack inventory reconciliation could not be verified', $audit + ['variant_id' => $variant->id]);
                } elseif ($ownsInventory) {
                    Cache::forget($errorKey);
                }

                if ($before !== null && strtoupper((string) $before['product_status']) === 'ACTIVE') {
                    $this->notifyStackAvailabilityDiscrepancy($draft, $product, $variant, $components, $shouldTrack, $before, $after, $error, $outcome);
                }
            } finally {
                $lock->release();
            }
        }

        return $result;
    }

    private function storeObservedStackInventory(Variant $variant, array $observed, ?string $error): bool
    {
        return DB::transaction(function () use ($variant, $observed, $error): bool {
            $latest = Variant::lockForUpdate()->findOrFail($variant->id);
            if ((int) $latest->inventory_write_version !== (int) $variant->inventory_write_version) {
                return false;
            }
            $variant = $latest;
            $variant->forceFill([
                'inventory_tracked' => $observed['tracked'],
                'inventory_qty' => $observed['available_quantity'],
                'current_inventory_quantity' => $observed['available_quantity'],
                'current_available_quantity' => $observed['available_quantity'],
                'current_on_hand_quantity' => $observed['on_hand_quantity'],
                'current_committed_quantity' => $observed['committed_quantity'],
                'inventory_location_count' => $observed['location_count'],
                'shopify_available_for_sale' => $observed['available_for_sale'],
                'inventory_local_dirty' => $error !== null,
                'inventory_sync_error' => $error,
            ]);
            if ($observed['inventory_policy'] !== '') {
                $variant->inventory_policy = $observed['inventory_policy'];
            }
            if ($error !== null) {
                $variant->inventory_sync_batch_id = 'stack_sellability_live_pending';
            } elseif (str_starts_with((string) $variant->inventory_sync_batch_id, 'stack_sellability_')) {
                $variant->inventory_sync_batch_id = 'stack_sellability_live';
            }
            $changed = $variant->isDirty();
            if ($changed) {
                $variant->inventory_last_synced_at = $observed['observed_at'];
                $variant->saveQuietly();
            }

            return $changed;
        });
    }

    private function matchesExpectedInventory(array $observed, bool $shouldTrack): bool
    {
        return $observed['tracked'] === $shouldTrack
            && (! $shouldTrack || ($observed['available_quantity'] === 0
                && $observed['inventory_policy'] === 'deny'
                && $observed['available_for_sale'] !== true
                && ! ($observed['has_nonzero_location_stock'] ?? false)));
    }

    private function notifyStackAvailabilityDiscrepancy(
        NewProductDraft $draft,
        Product $product,
        Variant $variant,
        Collection $components,
        bool $shouldTrack,
        array $before,
        ?array $after,
        ?string $error,
        string $outcome,
    ): void {
        $key = 'stack-sellability:availability-alert:'.$variant->id;
        $blockedReady = ! $shouldTrack && $before['tracked'] && $before['available_quantity'] <= 0
            && $before['inventory_policy'] === 'deny' && $before['available_for_sale'] !== true;
        $saleDespiteShortage = $shouldTrack && $before['available_for_sale'] === true;
        if (! $blockedReady && ! $saleDespiteShortage) {
            Cache::forget($key);

            return;
        }

        $corrected = $after !== null && $this->matchesExpectedInventory($after, $shouldTrack);
        $stillUnavailable = $corrected && ! $shouldTrack && $after['available_for_sale'] === false;
        if ($stillUnavailable) {
            $outcome = 'Tracking disabled and verified in Shopify. Shopify still reports the variant unavailable for sale.';
        }
        $episode = [$shouldTrack, $before['tracked'], $before['available_quantity'], $before['inventory_policy'], $outcome];
        $recipient = trim((string) config('services.shopify.untracked_stack_alert_email'));
        if ($recipient === '' || Cache::get($key) === $episode) {
            return;
        }

        $required = $draft->configuredStackComponentQuantities();
        $availability = $components->map(function (Product $component) use ($required): string {
            $details = $this->componentPayload($component);
            $available = $details['current_stock'] ?? 'untracked';

            return "- {$details['title']} ({$details['sku']}): {$available} available, {$required[$component->id]} required";
        });
        $body = implode("\n", [
            "Stack: {$product->title}",
            "SKU: {$variant->sku}",
            $shouldTrack ? 'At least one component has insufficient inventory:' : 'All required components are available:',
            ...$availability->all(),
            'Previous Shopify inventory tracking: '.($before['tracked'] ? 'On' : 'Off'),
            'Previous Shopify available quantity: '.($before['available_quantity'] ?? 'Not tracked'),
            'Previous Shopify inventory policy: '.strtoupper($before['inventory_policy']),
            'Previous Shopify availability for sale: '.$this->formatShopifySellability($before),
            'Expected Shopify inventory tracking: '.($shouldTrack ? 'On' : 'Off'),
            'Expected Shopify available quantity: '.($shouldTrack ? '0 at each location' : 'Not restricted by inventory'),
            ...($shouldTrack ? ['Expected Shopify inventory policy: DENY'] : []),
            'Corrected Shopify inventory tracking: '.match ($after['tracked'] ?? null) {
                false => 'Off',
                true => 'On',
                null => 'Unverified',
            },
            'Observed Shopify inventory policy after correction: '.strtoupper($after['inventory_policy'] ?? 'unverified'),
            'Observed Shopify available quantity after correction: '.($after['available_quantity'] ?? ($after ? 'Not tracked' : 'Unverified')),
            'Observed Shopify availability for sale after correction: '.$this->formatShopifySellability($after),
            'Correction outcome: '.$outcome,
            ...($error ? ["Details: {$error}"] : []),
            ProductResource::getUrl('edit', ['record' => $product]),
        ]);

        try {
            $subject = $corrected
                ? ($shouldTrack ? 'Incorrectly sellable stack blocked' : ($stillUnavailable ? 'Stack inventory tracking corrected' : 'Stack availability restored'))
                : 'Stack inventory correction failed';
            Mail::raw($body, fn ($message) => $message->to($recipient)
                ->subject($subject.': '.$variant->sku));
            if ($corrected) {
                Cache::forget($key);
            } else {
                Cache::forever($key, $episode);
            }
        } catch (\Exception $exception) {
            report($exception);
        }
    }

    private function formatShopifySellability(?array $observation): string
    {
        return match ($observation['available_for_sale'] ?? null) {
            true => 'Available',
            false => 'Unavailable',
            null => 'Unverified',
        };
    }

    /**
     * @param  array<string, mixed>  $componentIssue
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function forceUnsellableForIssue(
        NewProductDraft $draft,
        array $componentIssue,
        ?int $userId,
        bool $dryRun,
        array $result,
    ): array {
        $stackProduct = $this->findProductForDraft($draft);
        if (! $stackProduct instanceof Product) {
            $result['missing_stack_product']++;
        }

        $changed = $this->draftNeedsUnsellableUpdate($draft)
            || ($stackProduct instanceof Product && $this->productNeedsUnsellableUpdate($stackProduct));

        if (! $changed) {
            $result['already_unsellable']++;

            return $result;
        }

        if (! $dryRun) {
            $this->forceDraftUnsellable($draft);

            if ($stackProduct instanceof Product) {
                $this->forceProductUnsellable($stackProduct);
                $this->recordStackSnapshot($stackProduct, $userId);
            }
        }

        $result['forced_unsellable']++;
        $result['changes'][] = [
            'action' => 'disabled',
            'stack' => $this->stackPayload($draft, $stackProduct),
            'component' => $componentIssue,
        ];

        return $result;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function restoreSellable(NewProductDraft $draft, ?int $userId, bool $dryRun, array $result): array
    {
        $stackProduct = $this->findProductForDraft($draft);
        if (! $stackProduct instanceof Product) {
            $result['missing_stack_product']++;
        }

        $changed = $this->draftNeedsSellableRestore($draft)
            || ($stackProduct instanceof Product && $this->productNeedsSellableRestore($stackProduct));

        if (! $changed) {
            $result['already_sellable']++;

            return $result;
        }

        if (! $dryRun) {
            $this->restoreDraftSellable($draft);

            if ($stackProduct instanceof Product) {
                $this->restoreProductSellable($stackProduct);
                $this->recordStackSnapshot($stackProduct, $userId);
            }
        }

        $result['restored_sellable']++;
        $result['changes'][] = [
            'action' => 'restored',
            'stack' => $this->stackPayload($draft, $stackProduct),
            'component' => null,
        ];

        return $result;
    }

    /**
     * @param  array<int, int>  $componentIds
     * @return Collection<int, Product>
     */
    private function loadComponents(array $componentIds): Collection
    {
        return Product::query()
            ->with('variants')
            ->whereIn('id', $componentIds)
            ->get()
            ->keyBy('id');
    }

    /**
     * @param  Collection<int, Product>  $components
     * @return array<string, mixed>|null
     */
    private function firstComponentIssue(Collection $components, NewProductDraft $draft): ?array
    {
        $requiredQuantities = $draft->configuredStackComponentQuantities();

        foreach ($components as $componentId => $component) {
            if (! $this->sellabilityService->isLocallySellable($component)) {
                return $this->componentPayload($component);
            }

            $required = (int) ($requiredQuantities[$componentId] ?? 1);
            $variant = $this->primaryVariant($component);
            if ($variant instanceof Variant && ! $this->componentHasRequiredInventory(
                $component->status, $variant->inventory_tracked, $variant->inventory_qty, $required,
            )) {
                $payload = $this->componentPayload($component);
                $payload['reason'] = "Component needs {$required} units per Stack but only {$variant->inventory_qty} are available";

                return $payload;
            }
        }

        return null;
    }

    private function componentHasRequiredInventory(?string $status, bool $tracked, ?int $available, int $required): bool
    {
        return strtoupper(trim((string) $status)) === 'ACTIVE'
            && (! $tracked || ($available !== null && $available >= $required));
    }

    /**
     * @return array<string, mixed>
     */
    private function componentPayload(Product $product): array
    {
        $variant = $this->primaryVariant($product);

        return [
            'product_id' => (int) $product->id,
            'title' => trim((string) ($product->title ?? '')) ?: 'Product #'.$product->id,
            'handle' => trim((string) ($product->handle ?? '')) ?: null,
            'sku' => $variant instanceof Variant ? (trim((string) ($variant->sku ?? '')) ?: null) : null,
            'reason' => $this->sellabilityService->eligibilityReason($product) ?? 'Component is not sellable',
            'current_stock' => $variant instanceof Variant && $variant->inventory_tracked !== false && $variant->inventory_qty !== null
                ? (int) $variant->inventory_qty
                : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function stackPayload(NewProductDraft $draft, ?Product $product): array
    {
        return [
            'draft_id' => (int) $draft->id,
            'product_id' => $product instanceof Product ? (int) $product->id : null,
            'title' => trim((string) ($product?->title ?? $draft->title ?? '')) ?: 'Stack #'.$draft->id,
            'handle' => trim((string) ($product?->handle ?? $draft->handle ?? '')) ?: null,
            'sku' => trim((string) ($draft->sku ?? '')) ?: null,
        ];
    }

    /**
     * @param  array<int, int>  $componentIds
     * @param  array<int, bool>  $refreshedComponentProductIds
     * @return array{refreshed:int,failed:int}
     */
    private function refreshComponentsFromShopify(array $componentIds, array &$refreshedComponentProductIds, ?int $userId): array
    {
        $idsToRefresh = [];

        foreach ($componentIds as $productId) {
            if (isset($refreshedComponentProductIds[$productId])) {
                continue;
            }

            $idsToRefresh[] = $productId;
        }

        if ($idsToRefresh === []) {
            return ['refreshed' => 0, 'failed' => 0];
        }

        $products = Product::query()
            ->with('variants')
            ->whereIn('id', $idsToRefresh)
            ->get();

        $refreshed = 0;
        $failed = 0;

        foreach ($idsToRefresh as $productId) {
            $product = $products->first(fn (Product $candidate): bool => (int) $candidate->id === (int) $productId);

            if (! $product instanceof Product) {
                $refreshedComponentProductIds[$productId] = true;

                continue;
            }

            $summary = $this->inventorySyncService->refreshProduct($product, $userId, requireStatus: true);
            $productFailed = (int) ($summary['failed'] ?? 0);
            $refreshed += (int) ($summary['refreshed'] ?? 0);
            $failed += $productFailed;

            if ($productFailed === 0) {
                $refreshedComponentProductIds[$productId] = true;
            } else {
                logger()->warning('Could not refresh Shopify inventory for a stack component.', [
                    'component_product_id' => $productId,
                    'failures' => $summary['failures'],
                ]);
            }
        }

        return [
            'refreshed' => $refreshed,
            'failed' => $failed,
        ];
    }

    private function findProductForShopifyReference(string $shopifyProductId, string $handle): ?Product
    {
        return Product::query()
            ->where(function ($query) use ($shopifyProductId, $handle): void {
                $productIds = $this->productIdCandidates($shopifyProductId);
                if ($productIds !== []) {
                    $query->whereIn('shopify_id', $productIds);
                }

                if ($handle !== '') {
                    $method = $productIds !== [] ? 'orWhere' : 'where';
                    $query->{$method}('handle', $handle);
                }
            })
            ->orderBy('id')
            ->first();
    }

    private function findProductForDraft(NewProductDraft $draft): ?Product
    {
        $shopifyId = trim((string) ($draft->shopify_id ?? ''));
        if ($shopifyId !== '') {
            return Product::query()->whereIn('shopify_id', $this->productIdCandidates($shopifyId))->first();
        }

        $handle = trim((string) ($draft->handle ?? ''));
        if ($handle === '') {
            return null;
        }

        return Product::query()
            ->where('handle', $handle)
            ->first();
    }

    private function draftNeedsUnsellableUpdate(NewProductDraft $draft): bool
    {
        return $draft->variant_inventory_qty !== 0;
    }

    private function draftNeedsSellableRestore(NewProductDraft $draft): bool
    {
        return $draft->variant_inventory_qty !== null;
    }

    private function productNeedsUnsellableUpdate(Product $product): bool
    {
        $variant = $this->primaryVariant($product);

        return $variant instanceof Variant
            && ($variant->inventory_tracked !== true || (int) ($variant->inventory_qty ?? 0) !== 0);
    }

    private function productNeedsSellableRestore(Product $product): bool
    {
        $variant = $this->primaryVariant($product);

        return $variant instanceof Variant
            && ($variant->inventory_tracked !== false || $variant->inventory_qty !== null);
    }

    private function forceDraftUnsellable(NewProductDraft $draft): void
    {
        if (! $this->draftNeedsUnsellableUpdate($draft)) {
            return;
        }

        NewProductDraft::withoutEvents(function () use ($draft): void {
            $draft->forceFill(['variant_inventory_qty' => 0])->save();
        });
    }

    private function restoreDraftSellable(NewProductDraft $draft): void
    {
        if (! $this->draftNeedsSellableRestore($draft)) {
            return;
        }

        NewProductDraft::withoutEvents(function () use ($draft): void {
            $draft->forceFill(['variant_inventory_qty' => null])->save();
        });
    }

    private function forceProductUnsellable(Product $product): void
    {
        $variant = $this->primaryVariant($product);
        if (! $variant instanceof Variant || ! $this->productNeedsUnsellableUpdate($product)) {
            return;
        }

        InventoryOperationContext::run(function () use ($variant): void {
            $variant->inventory_tracked = true;
            $variant->inventory_qty = 0;
            $variant->inventory_sync_batch_id = 'stack_sellability_pending';
            $variant->save();
        });
    }

    private function restoreProductSellable(Product $product): void
    {
        $variant = $this->primaryVariant($product);
        if (! $variant instanceof Variant || ! $this->productNeedsSellableRestore($product)) {
            return;
        }

        InventoryOperationContext::run(function () use ($variant): void {
            $variant->inventory_tracked = false;
            $variant->inventory_qty = null;
            $variant->inventory_sync_batch_id = 'stack_sellability_pending';
            $variant->save();
        });
    }

    private function recordStackSnapshot(Product $stackProduct, ?int $userId): void
    {
        $freshProduct = $stackProduct->fresh(['variants']);
        if (! $freshProduct instanceof Product) {
            return;
        }

        $this->historyRecorder->record(
            $freshProduct,
            $userId,
            ProductInventorySnapshot::SOURCE_BUNDLE_COMPONENT_RULE,
        );
    }

    private function primaryVariant(Product $product): ?Variant
    {
        $product = $product->relationLoaded('variants')
            ? $product
            : $product->loadMissing('variants');

        $variant = $product->variants
            ->filter(fn ($variant): bool => $variant instanceof Variant)
            ->sortBy('id')
            ->first();

        return $variant instanceof Variant ? $variant : null;
    }

    private function isStackProduct(Product $product): bool
    {
        if ((bool) ($product->is_bundle ?? false)) {
            return true;
        }

        $tags = TagNormalizer::parseTokens((string) ($product->tags ?? ''));
        foreach ($tags as $tag) {
            if (
                in_array($tag, ['bundle', 'bundles', 'stack', 'stacks'], true)
                || str_ends_with($tag, '-bundle')
                || str_ends_with($tag, '-bundles')
                || str_ends_with($tag, '-stack')
                || str_ends_with($tag, '-stacks')
            ) {
                return true;
            }
        }

        $shopifyId = trim((string) ($product->shopify_id ?? ''));
        $handle = trim((string) ($product->handle ?? ''));

        if ($shopifyId === '' && $handle === '') {
            return false;
        }

        return NewProductDraft::query()
            ->whereNotNull('bundle_product_ids')
            ->where(function ($query) use ($shopifyId, $handle): void {
                if ($shopifyId !== '') {
                    $query->orWhere('shopify_id', $shopifyId);
                }

                if ($handle !== '') {
                    $query->orWhere('handle', $handle);
                }
            })
            ->get()
            ->contains(fn (NewProductDraft $draft): bool => $this->normalizeProductIds($draft->bundle_product_ids) !== []);
    }

    private function isTestDraft(NewProductDraft $draft, string $testToken): bool
    {
        return $this->containsTestToken($draft->title, $testToken)
            || $this->containsTestToken($draft->handle, $testToken)
            || $this->containsTestToken($draft->sku, $testToken);
    }

    private function isTestProduct(Product $product, string $testToken): bool
    {
        $product = $product->relationLoaded('variants')
            ? $product
            : $product->loadMissing('variants');

        return $this->containsTestToken($product->title, $testToken)
            || $this->containsTestToken($product->handle, $testToken)
            || $product->variants->contains(fn (Variant $variant): bool => $this->containsTestToken($variant->sku, $testToken));
    }

    private function containsTestToken(mixed $value, string $testToken): bool
    {
        return str_contains(strtolower((string) $value), $testToken);
    }

    /**
     * @return array<int, int>
     */
    private function normalizeProductIds(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $normalized = [];
        $seen = [];

        foreach ($value as $id) {
            $id = (int) $id;
            if ($id <= 0 || isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $normalized[] = $id;
        }

        return $normalized;
    }

    /**
     * @return array<int, string>
     */
    private function inventoryItemCandidates(string $inventoryItemId): array
    {
        $id = trim($inventoryItemId);
        $candidates = [$id];

        if (preg_match('/^gid:\/\/shopify\/InventoryItem\/(\d+)$/', $id, $matches) === 1) {
            $candidates[] = $matches[1];
        } elseif (preg_match('/^\d+$/', $id) === 1) {
            $candidates[] = 'gid://shopify/InventoryItem/'.$id;
        }

        return array_values(array_unique(array_filter($candidates)));
    }

    /**
     * @return array<int, string>
     */
    private function productIdCandidates(string $shopifyProductId): array
    {
        $id = trim($shopifyProductId);
        if ($id === '') {
            return [];
        }

        $candidates = [$id];

        if (preg_match('/^gid:\/\/shopify\/Product\/(\d+)$/', $id, $matches) === 1) {
            $candidates[] = $matches[1];
        } elseif (preg_match('/^\d+$/', $id) === 1) {
            $candidates[] = 'gid://shopify/Product/'.$id;
        }

        return array_values(array_unique(array_filter($candidates)));
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyResult(bool $dryRun): array
    {
        return [
            'checked' => 0,
            'with_associations' => 0,
            'affected_stacks' => 0,
            'all_components_sellable' => 0,
            'missing_components' => 0,
            'forced_unsellable' => 0,
            'already_unsellable' => 0,
            'restored_sellable' => 0,
            'already_sellable' => 0,
            'missing_stack_product' => 0,
            'skipped_non_test_stack' => 0,
            'skipped_non_test_components' => 0,
            'skipped_locked_stacks' => 0,
            'skipped_stack_product_webhook' => 0,
            'missing_inventory_item_variant' => 0,
            'missing_product_update_product' => 0,
            'shopify_component_refreshes' => 0,
            'shopify_component_refresh_failures' => 0,
            'shopify_refresh_failed_stacks' => 0,
            'shopify_stack_verification_failures' => 0,
            'changes' => [],
            'dry_run' => $dryRun,
        ];
    }

    /**
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $source
     */
    private function mergeResult(array &$target, array $source): void
    {
        foreach ($source as $key => $value) {
            if ($key === 'dry_run') {
                continue;
            }

            if ($key === 'changes' && is_array($value)) {
                $target['changes'] = array_merge($target['changes'], $value);

                continue;
            }

            if (is_int($value) && array_key_exists($key, $target)) {
                $target[$key] += $value;
            }
        }
    }
}
