<?php

namespace App\Services;

use App\Jobs\ProcessManualStockTransactionJob;
use App\Models\ChangeLog;
use App\Models\ManualStockTransaction;
use App\Models\ManualStockTransactionImpact;
use App\Models\NewProductDraft;
use App\Models\Product;
use App\Models\Variant;
use App\Services\Inventory\InventoryAuditContext;
use App\Services\ManualStock\ManualStockOrderNotifier;
use App\Services\Shopify\ShopifyInventoryAdjustmentService;
use App\Services\Shopify\ShopifyRateLimitException;
use App\Services\Shopify\ShopifyUncertainMutationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class ManualStockTransactionService
{
    private int $resumeDelaySeconds = 0;

    public function __construct(private readonly ShopifyInventoryAdjustmentService $inventory) {}

    /**
     * @return array{product: Product, variant: ?Variant, is_stack: bool, parts: array<int, int>}
     */
    public function resolvePurchasedProduct(Product $product): array
    {
        $product->loadMissing('variants');
        $draft = $this->stackDraft($product);
        if ($draft) {
            $variant = $product->variants->first(fn (Variant $candidate): bool => trim((string) $candidate->sku) !== '')
                ?? $product->variants->first();

            return ['product' => $product, 'variant' => $variant, 'is_stack' => true, 'parts' => $this->components($draft)];
        }
        $variant = $this->singleVariant($product);

        return ['product' => $product, 'variant' => $variant, 'is_stack' => false, 'parts' => [$variant->id => 1]];
    }

    /**
     * Live Shopify preview for the order form. CMS inventory is never used as a substitute.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{lines: list<array<string, mixed>>, warnings: list<array<string, mixed>>, unverified: bool, unverified_message: ?string, fingerprint: ?string, product_count: int, unit_count: int}
     */
    public function previewLines(array $lines, bool $historical): array
    {
        $lines = array_values($lines);
        $empty = [
            'lines' => [], 'warnings' => [], 'unverified' => false, 'unverified_message' => null,
            'fingerprint' => null, 'product_count' => 0, 'unit_count' => 0,
        ];
        if ($lines === []) {
            return $empty;
        }

        $resultLines = [];
        $errors = [];
        $demand = [];
        foreach ($lines as $index => $line) {
            $product = Product::query()->with('variants')->find((int) ($line['product_id'] ?? 0));
            $quantity = (int) ($line['quantity'] ?? 0);
            if (! $product instanceof Product || $quantity < 1) {
                $errors[] = 'Line '.($index + 1).' needs a product and a positive whole quantity.';
                $resultLines[] = $this->previewRow($line, 'invalid', 'Enter a positive whole number.');

                continue;
            }
            try {
                $resolved = $this->resolvePurchasedProduct($product);
            } catch (Throwable $exception) {
                $errors[] = $exception->getMessage();
                $resultLines[] = $this->previewRow($line, 'invalid', $exception->getMessage());

                continue;
            }
            $resultLines[] = [
                'product_id' => $product->id,
                'sku' => (string) ($line['sku'] ?: $resolved['variant']?->sku),
                'product_title' => $product->title,
                'quantity' => $quantity,
                'is_stack' => $resolved['is_stack'],
                'status' => $historical ? 'historical' : 'pending',
                'shopify_available' => null,
                'projected_remaining' => null,
                'message' => $resolved['is_stack'] ? 'Inventory is deducted from stack components.' : null,
                'variant_ids' => array_map('intval', array_keys($resolved['parts'])),
            ];
            foreach ($resolved['parts'] as $variantId => $perUnit) {
                $variant = Variant::query()->with('product')->findOrFail($variantId);
                $required = $quantity * (int) $perUnit;
                $demand[$variantId] ??= ['variant' => $variant, 'quantity' => 0];
                $demand[$variantId]['quantity'] += $required;
            }
        }

        $warnings = [];
        $unverified = $errors !== [];
        $unverifiedMessage = $errors === [] ? null : implode(' ', array_unique($errors));
        $live = [];
        if (! $historical && ! $unverified) {
            try {
                $live = $this->readLiveMap(array_map(fn (array $entry) => $entry['variant'], $demand));
            } catch (Throwable $exception) {
                $unverified = true;
                $unverifiedMessage = 'Shopify inventory could not be verified: '.$exception->getMessage();
                $live = [];
            }
        }

        if ($historical) {
            foreach ($resultLines as &$row) {
                $row['status'] = ($row['status'] ?? '') === 'invalid' ? 'invalid' : 'historical';
            }
            unset($row);
        } elseif ($unverified) {
            foreach ($resultLines as &$row) {
                if (($row['status'] ?? '') !== 'invalid') {
                    $row['status'] = 'unverified';
                }
                $row['shopify_available'] = null;
                $row['projected_remaining'] = null;
            }
            unset($row);
        } else {
            foreach ($demand as $variantId => $entry) {
                $onHand = (int) $live[$variantId]['on_hand'];
                $requested = (int) $entry['quantity'];
                $shortfall = $requested - $onHand;
                if ($shortfall > 0) {
                    $warnings[] = [
                        'variant_id' => (int) $variantId,
                        'sku' => (string) $entry['variant']->sku,
                        'product_title' => (string) ($entry['variant']->product?->title ?: $entry['variant']->sku),
                        'quantity' => $requested,
                        'available' => (int) $live[$variantId]['available'],
                        'committed' => (int) ($live[$variantId]['committed'] ?? 0),
                        'reserved' => (int) ($live[$variantId]['reserved'] ?? 0),
                        'on_hand' => $onHand,
                        'shortfall' => $shortfall,
                        'projected_remaining' => $onHand - $requested,
                        'location_id' => (string) $live[$variantId]['location_id'],
                    ];
                }
            }
            $shortIds = array_column($warnings, 'variant_id');
            foreach ($resultLines as &$row) {
                if (($row['status'] ?? '') === 'invalid') {
                    continue;
                }
                $ids = $row['variant_ids'] ?? [];
                $row['status'] = array_intersect($ids, $shortIds) !== [] ? 'insufficient' : 'ok';
                $tight = null;
                $limitedBy = null;
                foreach ($ids as $id) {
                    if (! isset($live[$id], $demand[$id])) {
                        continue;
                    }
                    $remaining = (int) $live[$id]['on_hand'] - (int) $demand[$id]['quantity'];
                    if ($tight === null || $remaining < $tight['remaining']) {
                        $tight = [
                            'on_hand' => (int) $live[$id]['on_hand'],
                            'available' => (int) $live[$id]['available'],
                            'committed' => (int) ($live[$id]['committed'] ?? 0),
                            'reserved' => (int) ($live[$id]['reserved'] ?? 0),
                            'remaining' => $remaining,
                        ];
                        $limitedBy = (string) $demand[$id]['variant']->sku;
                    }
                }
                if ($tight !== null) {
                    $row['shopify_on_hand'] = $tight['on_hand'];
                    $row['shopify_available'] = $tight['available'];
                    $row['shopify_committed'] = $tight['committed'];
                    $row['shopify_reserved'] = $tight['reserved'];
                    $row['projected_remaining'] = $tight['remaining'];
                    if (($row['is_stack'] ?? false) && $limitedBy) {
                        $row['message'] = 'Limited by component '.$limitedBy.'.';
                    }
                }
            }
            unset($row);
        }

        return [
            'lines' => $resultLines,
            'warnings' => $warnings,
            'unverified' => $unverified,
            'unverified_message' => $unverifiedMessage,
            'fingerprint' => $warnings === [] ? null : $this->fingerprint($warnings),
            'product_count' => count(array_filter($lines, fn (array $line): bool => (int) ($line['product_id'] ?? 0) > 0)),
            'unit_count' => array_sum(array_map(fn (array $line): int => max(0, (int) ($line['quantity'] ?? 0)), $lines)),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function fingerprint(array $rows): string
    {
        $normalized = collect($rows)->map(fn (array $row): array => [
            'variant_id' => (int) $row['variant_id'],
            'sku' => (string) ($row['sku'] ?? ''),
            'quantity' => (int) $row['quantity'],
            'available' => (int) $row['available'],
            'on_hand' => (int) $row['on_hand'],
            'location_id' => (string) ($row['location_id'] ?? ''),
        ])->sortBy('variant_id')->values()->all();

        return hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));
    }

    public function prepare(ManualStockTransaction $transaction, ?int $userId = null): ManualStockTransaction
    {
        if (! $transaction->is_historical) {
            app(InventoryAccessService::class)->authorizeInventory($userId ?? auth()->id());
        }
        if ($transaction->impacts()->where('status', 'completed')->exists()) {
            throw new RuntimeException('This transaction has already changed inventory and cannot be rebuilt.');
        }

        $transaction->load('items.product.variants');
        if ($transaction->items->isEmpty()) {
            throw new RuntimeException('Add at least one product before preparing the transaction.');
        }

        $aggregated = [];
        foreach ($transaction->items as $item) {
            $product = $item->product;
            if (! $product || $item->quantity < 1) {
                throw new RuntimeException('Every line requires a valid product and positive quantity.');
            }
            $resolved = $this->resolvePurchasedProduct($product);
            $item->update([
                'product_title' => $product->title,
                'sku' => $item->sku ?: $resolved['variant']?->sku,
                'variant_id' => $item->variant_id ?: $resolved['variant']?->id,
                'is_stack' => $resolved['is_stack'],
                'processing_result' => $resolved['is_stack'] ? 'Expanded into stack components.' : 'Direct product inventory.',
            ]);

            foreach ($resolved['parts'] as $variantId => $perUnit) {
                $variant = Variant::query()->with('product')->findOrFail($variantId);
                $required = $item->quantity * $perUnit;
                $aggregated[$variantId] ??= ['variant' => $variant, 'quantity' => 0, 'sources' => []];
                $aggregated[$variantId]['quantity'] += $required;
                $aggregated[$variantId]['sources'][] = [
                    'item_id' => $item->id, 'product' => $product->title, 'ordered_quantity' => $item->quantity,
                    'component_quantity_each' => $perUnit, 'component_quantity_total' => $required,
                ];
            }
        }

        $liveByVariant = [];
        if (! $transaction->is_historical) {
            try {
                $liveByVariant = $this->readLiveMap(array_map(fn (array $entry) => $entry['variant'], $aggregated));
            } catch (Throwable $exception) {
                $transaction->impacts()->delete();
                $transaction->update([
                    'status' => 'needs_attention',
                    'inventory_update_status' => 'unverified',
                    'last_error' => 'Shopify inventory could not be verified: '.$exception->getMessage(),
                ]);
                $this->clearOverride($transaction);
                throw new RuntimeException($transaction->last_error, 0, $exception);
            }
        }

        $transaction->impacts()->delete();
        $insufficient = [];
        foreach ($aggregated as $variantId => $entry) {
            /** @var Variant $variant */
            $variant = $entry['variant'];
            $live = $liveByVariant[$variantId] ?? null;
            if (is_array($live) && (int) $live['on_hand'] < (int) $entry['quantity']) {
                $insufficient[] = ($variant->sku ?: $variant->product?->title).' on hand '.(int) $live['on_hand'].', requested '.(int) $entry['quantity'].', shortfall '.((int) $entry['quantity'] - (int) $live['on_hand']);
            }
            $transaction->impacts()->create([
                'variant_id' => $variant->id, 'sku' => (string) $variant->sku,
                'product_title' => (string) ($variant->product?->title ?: $variant->sku),
                'quantity_required' => $entry['quantity'], 'sources' => $entry['sources'],
                'available_before' => $live['available'] ?? null, 'on_hand_before' => $live['on_hand'] ?? null,
                'shopify_location_id' => $live['location_id'] ?? null,
                'idempotency_key' => (string) Str::uuid(), 'status' => $transaction->is_historical ? 'historical_pending' : 'pending',
            ]);
        }

        $transaction->update([
            'status' => $insufficient ? 'needs_attention' : 'ready',
            'inventory_update_status' => $transaction->is_historical ? 'historical_pending' : ($insufficient ? 'blocked' : 'previewed'),
            'last_error' => $insufficient ? ManualStockTransaction::ON_HAND_BLOCKED.' '.implode('; ', $insufficient) : null,
        ]);

        return $transaction->fresh(['items', 'impacts']);
    }

    public function authoriseOverride(ManualStockTransaction $transaction, int $userId, ?string $expectedFingerprint = null): ManualStockTransaction
    {
        if ($transaction->is_historical || $transaction->processing_mode === ManualStockTransaction::MODE_HISTORICAL) {
            throw new RuntimeException('Historical transactions do not authorise Shopify inventory overrides.');
        }
        $transaction->load('impacts');
        $snapshot = $this->overrideSnapshot($transaction);
        if ($snapshot === []) {
            throw new RuntimeException('No insufficient Shopify inventory needs authorisation.');
        }
        $fingerprint = $this->fingerprint($snapshot);
        if ($expectedFingerprint !== null && ! hash_equals($fingerprint, $expectedFingerprint)) {
            $this->clearOverride($transaction);
            $transaction->update([
                'status' => 'needs_attention',
                'inventory_update_status' => 'blocked',
                'last_error' => 'Shopify inventory changed after confirmation. Review the updated quantities and confirm again.',
            ]);
            throw new RuntimeException($transaction->last_error);
        }

        $transaction->update([
            'inventory_override_authorised' => true,
            'inventory_override_authorised_by' => $userId,
            'inventory_override_authorised_at' => now(),
            'inventory_override_fingerprint' => $fingerprint,
            'inventory_override_snapshot' => $snapshot,
            'status' => 'ready',
            'inventory_update_status' => 'override_authorised',
            'last_error' => null,
        ]);

        return $transaction->fresh(['items', 'impacts']);
    }

    public function process(ManualStockTransaction $transaction, ?int $userId = null, ?int $lineLimit = null): ManualStockTransaction
    {
        if (! $transaction->is_historical) {
            app(InventoryAccessService::class)->authorizeInventory($userId ?? auth()->id());
        }
        if ($transaction->impacts()->doesntExist()) {
            $transaction = $this->prepare($transaction, $userId);
        }
        $transaction = DB::transaction(function () use ($transaction, $userId): ManualStockTransaction {
            $locked = ManualStockTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            if ($locked->status === 'completed') {
                return $locked;
            }
            $locked->update([
                'status' => 'processing',
                'inventory_update_status' => 'processing',
                'processed_by' => $userId,
                'last_error' => null,
                'deduction_heartbeat_at' => now(),
            ]);

            return $locked;
        });
        if ($transaction->status === 'completed') {
            return $this->notifyCompletion($transaction);
        }

        if ($transaction->is_historical || $transaction->processing_mode === ManualStockTransaction::MODE_HISTORICAL) {
            $transaction->impacts()->whereNotIn('status', ['completed'])->update(['status' => 'historical', 'processed_at' => now()]);
            $this->clearOverride($transaction);
            $transaction->update(['status' => 'completed', 'inventory_update_status' => 'historical_no_adjustment', 'processed_by' => $userId, 'processed_at' => now(), 'last_error' => null]);
            $this->audit($transaction, $userId, 'historical_recorded');

            return $transaction->fresh(['impacts']);
        }

        $uncertainQuery = $transaction->impacts()->with('variant.product')->whereIn('status', ['processing', 'uncertain'])->orderBy('id');
        if ($lineLimit !== null) {
            $uncertainQuery->limit($lineLimit);
        }
        foreach ($uncertainQuery->get() as $impact) {
            $decision = $this->reconcileUncertainImpact($transaction, $impact, $userId);
            if ($decision === 'throttle') {
                return $this->pauseForThrottle($transaction, $this->resumeDelaySeconds);
            }
            if ($decision === 'attention') {
                return $transaction->fresh(['impacts']);
            }
        }

        $pendingQuery = $transaction->impacts()->with('variant.product')->orderBy('id');
        $pending = $lineLimit === null
            ? $pendingQuery->where('status', '!=', 'completed')->get()
            : $pendingQuery->where('status', 'pending')->limit($lineLimit)->get();
        $liveById = [];
        if ($pending->isNotEmpty()) {
            app(InventoryAccessService::class)->authorizeInventory($userId ?? auth()->id());
            try {
                $liveById = $this->liveQuantitiesForImpacts($pending);
            } catch (Throwable $exception) {
                if ($this->isThrottle($exception)) {
                    return $this->pauseForThrottle($transaction, $exception instanceof ShopifyRateLimitException ? $exception->retryAfterSeconds : 15);
                }
                $paused = $this->pauseForAttention($transaction, 'Shopify inventory could not be verified: '.$exception->getMessage(), 'unverified');
                if ($lineLimit !== null) {
                    return $paused;
                }
                throw new RuntimeException($paused->last_error, 0, $exception);
            }
            foreach ($pending as $impact) {
                $live = $liveById[$impact->id];
                $impact->update(array_filter([
                    'available_before' => $impact->attempts === 0 ? $live['available'] : null,
                    'on_hand_before' => $impact->attempts === 0 ? $live['on_hand'] : null,
                    'shopify_location_id' => $live['location_id'],
                ], fn ($value) => $value !== null));
                $impact->refresh();
            }
        }

        $outstanding = $transaction->impacts()->with('variant.product')->where('status', '!=', 'completed')->orderBy('id')->get();
        if ($outstanding->isNotEmpty() && $outstanding->count() !== $pending->count()) {
            try {
                $liveById += $this->liveQuantitiesForImpacts($outstanding->reject(fn ($impact): bool => isset($liveById[$impact->id])));
            } catch (Throwable $exception) {
                if ($this->isThrottle($exception)) {
                    return $this->pauseForThrottle($transaction, $exception instanceof ShopifyRateLimitException ? $exception->retryAfterSeconds : 15);
                }
                $paused = $this->pauseForAttention($transaction, 'Shopify inventory could not be verified: '.$exception->getMessage(), 'unverified');
                if ($lineLimit !== null) {
                    return $paused;
                }
                throw new RuntimeException($paused->last_error, 0, $exception);
            }
        }
        $short = $outstanding->filter(fn ($impact): bool => isset($liveById[$impact->id]) && (int) $liveById[$impact->id]['on_hand'] < (int) $impact->quantity_required)->values();
        if ($short->isNotEmpty()) {
            $details = $short->map(fn ($impact): string => "{$impact->sku}: on hand {$liveById[$impact->id]['on_hand']}, requested {$impact->quantity_required}, shortfall ".((int) $impact->quantity_required - (int) $liveById[$impact->id]['on_hand']))->implode('; ');
            $paused = $this->pauseForAttention($transaction, ManualStockTransaction::ON_HAND_BLOCKED.' '.$details);
            if ($lineLimit !== null) {
                return $paused;
            }
            throw new RuntimeException($paused->last_error);
        }

        $started = microtime(true);
        $processedLines = 0;
        foreach ($pending as $impact) {
            if ($lineLimit !== null && $processedLines > 0 && (microtime(true) - $started) >= (int) config('manual_stock.batch_seconds', 40)) {
                break;
            }
            $processedLines++;
            if ($impact->status === 'failed' && $impact->mutation_attempted_at !== null) {
                $impact->update([
                    'idempotency_key' => (string) Str::uuid(),
                    'mutation_attempted_at' => null,
                ]);
            }
            $live = $liveById[$impact->id];
            $expectedOnHand = (int) $live['on_hand'];
            $expectedAvailable = (int) $live['available'] - (int) $impact->quantity_required;
            $expectedOnHandAfter = $expectedOnHand - (int) $impact->quantity_required;
            if ($expectedOnHandAfter < 0) {
                $paused = $this->pauseForAttention($transaction, ManualStockTransaction::ON_HAND_BLOCKED." {$impact->sku}: on hand {$expectedOnHand}, requested {$impact->quantity_required}, shortfall ".($impact->quantity_required - $expectedOnHand));
                if ($lineLimit !== null) {
                    return $paused;
                }
                throw new RuntimeException($paused->last_error);
            }
            try {
                app(InventoryAccessService::class)->authorizeInventory($userId ?? auth()->id());
                $impact->increment('attempts');
                $impact->update([
                    'status' => 'processing',
                    'error_message' => null,
                    'expected_available_after' => $expectedAvailable,
                    'expected_on_hand_after' => $expectedOnHandAfter,
                    'mutation_attempted_at' => $impact->mutation_attempted_at ?? now(),
                ]);
                $transaction->forceFill(['deduction_heartbeat_at' => now()])->save();
                $response = $this->inventory->decreaseOnHand(
                    $impact->variant,
                    (int) $impact->quantity_required,
                    "gid://la-cms/ManualStockTransaction/{$transaction->id}/Impact/{$impact->id}",
                    (string) $impact->idempotency_key,
                    $impact->shopify_location_id,
                    $expectedOnHand,
                    $this->deductionAudit($transaction, $impact, $userId, false, $expectedOnHand, $expectedOnHandAfter),
                    false,
                );
                $after = null;
                $readError = null;
                try {
                    $after = $this->inventory->currentQuantities($impact->variant, $impact->shopify_location_id);
                } catch (Throwable $exception) {
                    $readError = 'Deduction was confirmed but Shopify quantities could not be read back: '.$exception->getMessage();
                }
                $onHandAfter = is_array($after) ? $after['on_hand'] : $this->reportedOnHand($response);
                if (is_array($after)) {
                    $impact->variant->update([
                        'current_available_quantity' => $after['available'],
                        'current_on_hand_quantity' => $after['on_hand'],
                        'current_committed_quantity' => $after['committed'],
                        'inventory_last_synced_at' => now(),
                        'inventory_sync_error' => null,
                    ]);
                }
                $impact->update([
                    'status' => 'completed',
                    'shopify_response' => $response,
                    'available_after' => is_array($after) ? $after['available'] : null,
                    'on_hand_after' => $onHandAfter,
                    'expected_available_after' => $expectedAvailable,
                    'expected_on_hand_after' => $expectedOnHandAfter,
                    'processed_at' => now(),
                    'error_message' => $readError,
                ]);
                $impact->refresh();
                $this->auditImpact($transaction, $impact, $userId);
            } catch (Throwable $exception) {
                if ($this->isThrottle($exception)) {
                    $impact->update(['status' => 'pending', 'error_message' => null]);

                    return $this->pauseForThrottle($transaction, $exception instanceof ShopifyRateLimitException ? $exception->retryAfterSeconds : 15);
                }
                if ($this->isUncertain($exception)) {
                    $decision = $this->reconcileUncertainImpact($transaction, $impact->fresh(), $userId);
                    if ($decision === 'throttle') {
                        return $this->pauseForThrottle($transaction, $this->resumeDelaySeconds);
                    }
                    if ($decision === 'attention') {
                        return $transaction->fresh(['impacts']);
                    }
                    if ($decision === 'pending' && $lineLimit !== null) {
                        return $this->leaveProcessing($transaction);
                    }

                    continue;
                }
                if ($lineLimit !== null && $this->isRecoverable($exception) && (int) $impact->attempts < 5) {
                    $impact->update(['status' => 'pending', 'error_message' => $exception->getMessage()]);
                    $this->resumeDelaySeconds = max($this->resumeDelaySeconds, 15);

                    return $this->leaveProcessing($transaction);
                }
                $impact->update([
                    'status' => 'failed',
                    'error_message' => $exception->getMessage(),
                    'idempotency_key' => (string) Str::uuid(),
                    'mutation_attempted_at' => null,
                ]);
                $impact->refresh();
            }
        }

        $open = $transaction->impacts()->whereIn('status', ['pending', 'processing'])->count();
        if ($open > 0) {
            return $this->leaveProcessing($transaction);
        }

        $failed = $transaction->impacts()->where('status', 'failed')->count();
        $done = $transaction->impacts()->where('status', 'completed')->count();
        $readBack = $transaction->impacts()->where('status', 'completed')->whereNotNull('error_message')->count();
        $transaction->update([
            'status' => $failed ? ($done ? 'partially_failed' : 'failed') : 'completed',
            'inventory_update_status' => $failed ? ($done ? 'partial_failure' : 'failed') : 'completed',
            'processed_at' => $failed ? null : now(),
            'last_error' => $failed
                ? "{$failed} inventory adjustment(s) failed. Retry processes failed rows only."
                : ($readBack ? 'One or more deductions were confirmed, but Shopify quantities could not be read back afterwards.' : null),
        ]);

        $fresh = $this->notifyCompletion($transaction);
        if (in_array($fresh->status, ['failed', 'partially_failed'], true)) {
            app(ManualStockOrderNotifier::class)->sendIfAttentionRequired($fresh);
            $fresh->refresh();
        }

        return $fresh;
    }

    private function notifyCompletion(ManualStockTransaction $transaction): ManualStockTransaction
    {
        $fresh = $transaction->fresh(['impacts', 'items', 'creator']);
        if ($fresh->status === 'completed' && $fresh->inventory_update_status === 'completed' && ! $fresh->is_historical) {
            app(ManualStockOrderNotifier::class)->sendIfCompleted($fresh);
            $fresh->refresh();
        }

        return $fresh;
    }

    private function pauseForAttention(ManualStockTransaction $transaction, string $message, string $inventoryStatus = 'blocked'): ManualStockTransaction
    {
        $transaction->update([
            'status' => 'needs_attention',
            'inventory_update_status' => $inventoryStatus,
            'last_error' => $message,
            'deduction_heartbeat_at' => now(),
        ]);
        $fresh = $transaction->fresh(['impacts', 'items', 'creator']);
        app(ManualStockOrderNotifier::class)->sendIfAttentionRequired($fresh);

        return $fresh;
    }

    public function assertProcessingMode(mixed $mode): string
    {
        if (! is_string($mode) || ! array_key_exists($mode, ManualStockTransaction::PROCESSING_OPTIONS)) {
            throw ValidationException::withMessages([
                'processing_mode' => 'Please select an order processing option.',
            ]);
        }

        return $mode;
    }

    public function markPendingDeduction(ManualStockTransaction $transaction): ManualStockTransaction
    {
        if ($transaction->processing_mode !== ManualStockTransaction::MODE_DEFERRED || $transaction->is_historical) {
            throw new RuntimeException('Only a deferred order can be marked as pending Shopify deduction.');
        }
        $this->clearOverride($transaction);
        $transaction->update([
            'status' => 'ready',
            'inventory_update_status' => 'pending',
            'is_historical' => false,
            'last_error' => null,
        ]);

        return $transaction->fresh(['items', 'impacts']);
    }

    /**
     * Read live Shopify quantities for quantities that have not been deducted.
     * This does not authorise an override and does not change Shopify.
     *
     * @return array{short: list<array<string, mixed>>, fingerprint: ?string}
     */
    public function previewOutstanding(ManualStockTransaction $transaction): array
    {
        if ($transaction->is_historical || $transaction->processing_mode === ManualStockTransaction::MODE_HISTORICAL) {
            return ['short' => [], 'fingerprint' => null];
        }

        $transaction->load('impacts.variant.product', 'items');
        if ($transaction->impacts->isEmpty()) {
            $preview = $this->previewLines($transaction->items->map(fn ($item): array => [
                'product_id' => $item->product_id,
                'sku' => $item->sku,
                'product_title' => $item->product_title,
                'quantity' => (int) $item->quantity,
            ])->all(), false);
            if ($preview['unverified'] ?? false) {
                throw new RuntimeException($preview['unverified_message'] ?: 'Shopify inventory could not be verified.');
            }

            return [
                'short' => $preview['warnings'],
                'fingerprint' => $preview['fingerprint'],
            ];
        }

        $short = [];
        foreach ($transaction->impacts->where('status', '!=', 'completed') as $impact) {
            if (! $impact->variant) {
                throw new RuntimeException('A product on this order no longer has a Shopify variant.');
            }
            $live = $this->inventory->currentQuantities($impact->variant, $impact->shopify_location_id);
            if ((int) $live['on_hand'] >= (int) $impact->quantity_required) {
                continue;
            }
            $short[] = [
                'variant_id' => (int) $impact->variant_id,
                'sku' => (string) $impact->sku,
                'product_title' => (string) $impact->product_title,
                'quantity' => (int) $impact->quantity_required,
                'available' => (int) $live['available'],
                'committed' => (int) ($live['committed'] ?? 0),
                'reserved' => (int) ($live['reserved'] ?? 0),
                'on_hand' => (int) $live['on_hand'],
                'shortfall' => (int) $impact->quantity_required - (int) $live['on_hand'],
                'projected_remaining' => (int) $live['on_hand'] - (int) $impact->quantity_required,
                'location_id' => (string) $live['location_id'],
            ];
        }

        return [
            'short' => $short,
            'fingerprint' => $short === [] ? null : $this->fingerprint($short),
        ];
    }

    public function deductOutstanding(ManualStockTransaction $transaction, int $userId, bool $confirmOverride, ?string $expectedFingerprint): ManualStockTransaction
    {
        return $this->process($this->prepareForDeduction($transaction, $userId, $confirmOverride, $expectedFingerprint), $userId);
    }

    public function queueOutstanding(ManualStockTransaction $transaction, int $userId, bool $confirmOverride, ?string $expectedFingerprint): ManualStockTransaction
    {
        $transaction = $this->prepareForDeduction($transaction, $userId, $confirmOverride, $expectedFingerprint);
        $transaction->impacts()->where('status', 'failed')->get()->each(function (ManualStockTransactionImpact $impact): void {
            $impact->update([
                'status' => 'pending',
                'error_message' => null,
                'idempotency_key' => (string) Str::uuid(),
                'mutation_attempted_at' => null,
            ]);
        });
        $transaction->update([
            'status' => 'queued',
            'inventory_update_status' => 'queued',
            'processed_by' => $userId,
            'last_error' => null,
            'deduction_heartbeat_at' => now(),
            'attention_notification_fingerprint' => null,
        ]);
        $this->dispatchDeduction($transaction->id, $userId);

        return $transaction->fresh(['impacts', 'items', 'creator']);
    }

    public function dispatchDeduction(int $transactionId, ?int $userId, int $delaySeconds = 0): bool
    {
        $key = 'manual-stock-dispatch:'.$transactionId;
        $ttl = max((int) config('manual_stock.lock_seconds', 210), $delaySeconds + 30);
        if (! Cache::add($key, 1, now()->addSeconds($ttl))) {
            return false;
        }
        if ($delaySeconds > 0) {
            $delaySeconds += random_int(0, max(0, (int) config('manual_stock.throttle_jitter_seconds', 2)));
        }
        $pending = ProcessManualStockTransactionJob::dispatch($transactionId, $userId);
        if ($delaySeconds > 0) {
            $pending->delay(now()->addSeconds($delaySeconds));
        }

        return true;
    }

    /**
     * @return array{continue: bool, delay: int}
     */
    public function processQueuedBatch(int $transactionId, ?int $userId): array
    {
        $lockSeconds = max(150, (int) config('manual_stock.lock_seconds', 210));
        $local = Cache::lock('manual-stock-tx-'.$transactionId, $lockSeconds);
        if (! $local->get()) {
            return ['continue' => false, 'delay' => 0, 'owner' => false];
        }
        try {
            $transaction = ManualStockTransaction::query()->find($transactionId);
            if ($transaction instanceof ManualStockTransaction) {
                $transaction->forceFill(['deduction_heartbeat_at' => now()])->save();
            }
            $global = Cache::lock('manual-stock-shopify', $lockSeconds);
            if (! $global->get()) {
                return ['continue' => true, 'delay' => 15, 'owner' => true];
            }
            try {
                return $this->processOwnedBatch($transaction, $userId);
            } finally {
                $global->release();
            }
        } finally {
            $local->release();
        }
    }

    /**
     * @return array{continue: bool, delay: int, owner: bool}
     */
    private function processOwnedBatch(?ManualStockTransaction $transaction, ?int $userId): array
    {
        if (! $transaction instanceof ManualStockTransaction || $transaction->is_historical) {
            return ['continue' => false, 'delay' => 0, 'owner' => true];
        }
        if ($transaction->status === 'completed') {
            $this->notifyCompletion($transaction);

            return ['continue' => false, 'delay' => 0, 'owner' => true];
        }
        if ($transaction->status === 'needs_attention' && in_array($transaction->inventory_update_status, ['blocked', 'unverified'], true)) {
            return ['continue' => false, 'delay' => 0, 'owner' => true];
        }
        $this->resumeDelaySeconds = 0;
        $result = $this->process($transaction, $userId, max(1, (int) config('manual_stock.batch_limit', 8)));
        if (in_array($result->status, ['completed', 'failed', 'partially_failed', 'needs_attention'], true)) {
            return ['continue' => false, 'delay' => 0, 'owner' => true];
        }
        $open = $result->impacts()->whereIn('status', ['pending', 'processing'])->exists();

        return $open
            ? ['continue' => true, 'delay' => $this->resumeDelaySeconds, 'owner' => true]
            : ['continue' => false, 'delay' => 0, 'owner' => true];
    }

    public function recoverStaleTransactions(): int
    {
        $staleBefore = now()->subSeconds(max(30, (int) config('manual_stock.stale_seconds', 120)));
        $records = ManualStockTransaction::query()
            ->whereIn('status', ['queued', 'processing'])
            ->where(function ($query) use ($staleBefore): void {
                $query->whereNull('deduction_heartbeat_at')->orWhere('deduction_heartbeat_at', '<', $staleBefore);
            })
            ->get();
        $dispatched = 0;
        foreach ($records as $record) {
            if ($this->dispatchIfIdle($record)) {
                $dispatched++;
            }
        }

        return $dispatched;
    }

    public function recoverIfStale(ManualStockTransaction $transaction): void
    {
        if (! $transaction->deductionIsActive()) {
            return;
        }
        $heartbeat = $transaction->deduction_heartbeat_at;
        $staleAfter = max(30, (int) config('manual_stock.stale_seconds', 120));
        if ($heartbeat && $heartbeat->gt(now()->subSeconds($staleAfter))) {
            return;
        }
        $this->dispatchIfIdle($transaction);
    }

    private function dispatchIfIdle(ManualStockTransaction $transaction): bool
    {
        $lock = Cache::lock('manual-stock-tx-'.$transaction->id, max(150, (int) config('manual_stock.lock_seconds', 210)));
        if (! $lock->get()) {
            return false;
        }
        $lock->release();

        return $this->dispatchDeduction((int) $transaction->id, $transaction->processed_by ?: $transaction->created_by);
    }

    public function recoverInterrupted(int $transactionId, ?int $userId): void
    {
        $transaction = ManualStockTransaction::query()->find($transactionId);
        if (! $transaction || ! in_array($transaction->status, ['queued', 'processing'], true)) {
            return;
        }
        $key = 'manual-stock-interrupt:'.$transactionId;
        if (! Cache::has($key)) {
            Cache::put($key, 0, now()->addHour());
        }
        $attempts = (int) Cache::increment($key);
        if ($attempts > 8) {
            $this->pauseForAttention($transaction, 'Shopify inventory processing was interrupted repeatedly and needs review.');

            return;
        }
        $this->dispatchDeduction($transactionId, $userId, 10);
    }

    private function prepareForDeduction(ManualStockTransaction $transaction, int $userId, bool $confirmOverride, ?string $expectedFingerprint): ManualStockTransaction
    {
        if ($transaction->is_historical || $transaction->processing_mode === ManualStockTransaction::MODE_HISTORICAL) {
            throw new RuntimeException('Historical transactions do not deduct Shopify inventory.');
        }
        $this->assertProcessingMode($transaction->processing_mode);

        unset($confirmOverride, $expectedFingerprint);
        $transaction = $transaction->fresh(['impacts']) ?? $transaction;
        if ($transaction->impacts()->where('status', 'completed')->doesntExist()) {
            $transaction = $this->prepare($transaction, $userId);
        } else {
            $this->refreshOutstandingInventory($transaction);
            $transaction = $transaction->fresh(['impacts']);
        }

        $short = $transaction->impacts
            ->where('status', '!=', 'completed')
            ->filter(fn ($impact): bool => $impact->on_hand_before !== null && (int) $impact->on_hand_before < (int) $impact->quantity_required);
        if ($short->isNotEmpty()) {
            $details = $short->map(fn ($impact): string => "{$impact->sku}: on hand {$impact->on_hand_before}, requested {$impact->quantity_required}, shortfall ".((int) $impact->quantity_required - (int) $impact->on_hand_before))->implode('; ');
            $this->pauseForAttention($transaction, ManualStockTransaction::ON_HAND_BLOCKED.' '.$details);
            throw ValidationException::withMessages([
                'inventory' => ManualStockTransaction::ON_HAND_BLOCKED,
            ]);
        }

        return $transaction;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function overrideSnapshot(ManualStockTransaction $transaction): array
    {
        $transaction->loadMissing('impacts');

        return $transaction->impacts
            ->filter(fn ($impact): bool => $impact->available_before !== null && (int) $impact->available_before < (int) $impact->quantity_required)
            ->map(fn ($impact): array => [
                'variant_id' => (int) $impact->variant_id,
                'sku' => (string) $impact->sku,
                'product_title' => (string) $impact->product_title,
                'quantity' => (int) $impact->quantity_required,
                'available' => (int) $impact->available_before,
                'on_hand' => (int) $impact->on_hand_before,
                'projected_remaining' => (int) $impact->available_before - (int) $impact->quantity_required,
                'location_id' => (string) $impact->shopify_location_id,
            ])->sortBy('variant_id')->values()->all();
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function previewRow(array $line, string $status, ?string $message): array
    {
        return [
            'product_id' => (int) ($line['product_id'] ?? 0),
            'sku' => (string) ($line['sku'] ?? ''),
            'product_title' => (string) ($line['product_title'] ?? ''),
            'quantity' => (int) ($line['quantity'] ?? 0),
            'is_stack' => false,
            'status' => $status,
            'shopify_available' => null,
            'projected_remaining' => null,
            'message' => $message,
            'variant_ids' => [],
        ];
    }

    /**
     * @param  array<int, array{available: int, on_hand: int, location_id: string}>  $liveById
     * @param  Collection<int, ManualStockTransactionImpact>  $pending
     */
    private function overrideStillValid(ManualStockTransaction $transaction, array $liveById, Collection $pending): bool
    {
        if (! $transaction->inventory_override_authorised || ! is_array($transaction->inventory_override_snapshot) || $transaction->inventory_override_snapshot === []) {
            return false;
        }
        $snapshot = collect($transaction->inventory_override_snapshot);
        foreach ($pending as $impact) {
            $live = $liveById[$impact->id];
            if ((int) $live['available'] >= (int) $impact->quantity_required) {
                continue;
            }
            $row = $snapshot->first(fn ($candidate): bool => is_array($candidate) && (int) ($candidate['variant_id'] ?? 0) === (int) $impact->variant_id);
            if (! is_array($row)) {
                return false;
            }
            if ((int) $row['quantity'] !== (int) $impact->quantity_required
                || (int) $row['available'] !== (int) $live['available']
                || (int) $row['on_hand'] !== (int) $live['on_hand']
                || (string) $row['location_id'] !== (string) $live['location_id']) {
                return false;
            }
        }

        return true;
    }

    private function refreshOutstandingInventory(ManualStockTransaction $transaction): void
    {
        $transaction->load('impacts.variant');
        $outstanding = $transaction->impacts->where('status', '!=', 'completed')->values();
        if ($outstanding->isEmpty()) {
            return;
        }
        $liveById = $this->liveQuantitiesForImpacts($outstanding);
        foreach ($outstanding as $impact) {
            $live = $liveById[$impact->id];
            $impact->update([
                'available_before' => $live['available'],
                'on_hand_before' => $live['on_hand'],
                'shopify_location_id' => $live['location_id'],
            ]);
        }
    }

    /**
     * @param  Collection<int, ManualStockTransactionImpact>  $impacts
     * @return array<int, array{location_id:string,available:int,on_hand:int,committed:int}>
     */
    private function liveQuantitiesForImpacts(Collection $impacts): array
    {
        $liveById = [];
        foreach ($impacts->groupBy(fn (ManualStockTransactionImpact $impact): string => (string) $impact->shopify_location_id) as $locationId => $group) {
            $variants = $group->map(fn (ManualStockTransactionImpact $impact) => $impact->variant)->filter()->values()->all();
            if (count($variants) !== $group->count()) {
                throw new RuntimeException('A product on this order no longer has a Shopify variant.');
            }
            $byVariant = $this->readLiveMap($variants, $locationId !== '' ? (string) $locationId : null);
            foreach ($group as $impact) {
                if (! isset($byVariant[$impact->variant_id])) {
                    throw new RuntimeException('A product on this order no longer has a Shopify variant.');
                }
                $liveById[$impact->id] = $byVariant[$impact->variant_id];
            }
        }

        return $liveById;
    }

    /**
     * @param  array<int, Variant>  $variants
     * @return array<int, array{location_id:string,available:int,on_hand:int,committed:int}>
     */
    private function readLiveMap(array $variants, ?string $locationId = null): array
    {
        $variants = array_values(array_filter($variants));
        if ($variants === []) {
            return [];
        }
        if (count($variants) > 1) {
            try {
                $batched = $this->inventory->currentQuantitiesBatch($variants, $locationId);
                if (is_array($batched) && count($batched) === count($variants)) {
                    return $batched;
                }
            } catch (Throwable $exception) {
                if (! str_contains($exception::class, 'BadMethodCallException')) {
                    throw $exception;
                }
            }
        }
        $live = [];
        foreach ($variants as $variant) {
            $live[(int) $variant->id] = $this->inventory->currentQuantities($variant, $locationId);
        }

        return $live;
    }

    private function pauseForThrottle(ManualStockTransaction $transaction, int $retryAfterSeconds): ManualStockTransaction
    {
        $this->resumeDelaySeconds = max(1, $retryAfterSeconds);
        $transaction->update([
            'status' => 'processing',
            'inventory_update_status' => 'throttled',
            'last_error' => 'Shopify is temporarily limiting API requests. Inventory processing will resume automatically.',
            'deduction_heartbeat_at' => now(),
        ]);

        return $transaction->fresh(['impacts']);
    }

    private function leaveProcessing(ManualStockTransaction $transaction): ManualStockTransaction
    {
        $transaction->update([
            'status' => 'processing',
            'inventory_update_status' => $transaction->inventory_update_status === 'throttled' ? 'throttled' : 'processing',
            'deduction_heartbeat_at' => now(),
        ]);

        return $transaction->fresh(['impacts']);
    }

    private function reconcileUncertainImpact(ManualStockTransaction $transaction, ManualStockTransactionImpact $impact, ?int $userId): string
    {
        $impact->loadMissing('variant');
        $message = 'A Shopify inventory adjustment has an uncertain outcome. Review it before retrying. Automatic deduction was paused.';
        if ($impact->expected_on_hand_after === null || $impact->on_hand_before === null || ! $impact->variant || trim((string) $impact->idempotency_key) === '') {
            $impact->update(['status' => 'uncertain', 'error_message' => 'Shopify adjustment outcome is uncertain and could not be reconciled.']);
            $this->pauseForAttention($transaction, $message);

            return 'attention';
        }
        if ($impact->mutation_attempted_at === null || $impact->mutation_attempted_at->lt(now()->subHours(23))) {
            $impact->update(['status' => 'uncertain', 'error_message' => 'Shopify idempotency retention may have expired. The adjustment was not repeated.']);
            $this->pauseForAttention($transaction, 'Shopify idempotency retention may have expired for '.$impact->sku.'. The adjustment was not repeated.');

            return 'attention';
        }

        $expectedOnHand = (int) $impact->on_hand_before;
        if ($expectedOnHand - (int) $impact->quantity_required < 0) {
            $impact->update(['status' => 'uncertain', 'error_message' => ManualStockTransaction::ON_HAND_BLOCKED]);
            $this->pauseForAttention($transaction, ManualStockTransaction::ON_HAND_BLOCKED.' '.$impact->sku);

            return 'attention';
        }
        try {
            $response = $this->inventory->decreaseOnHand(
                $impact->variant,
                (int) $impact->quantity_required,
                "gid://la-cms/ManualStockTransaction/{$transaction->id}/Impact/{$impact->id}",
                (string) $impact->idempotency_key,
                $impact->shopify_location_id,
                $expectedOnHand,
                $this->deductionAudit($transaction, $impact, $userId, false, $expectedOnHand, (int) $impact->expected_on_hand_after),
                false,
            );
        } catch (Throwable $exception) {
            if ($this->isThrottle($exception)) {
                $this->resumeDelaySeconds = $exception instanceof ShopifyRateLimitException ? $exception->retryAfterSeconds : 15;

                return 'throttle';
            }
            $impact->update(['status' => 'uncertain', 'error_message' => $exception->getMessage()]);
            $this->pauseForAttention($transaction, $message);

            return 'attention';
        }

        $onHandAfter = $this->reportedOnHand($response);
        $impact->update([
            'status' => 'completed',
            'shopify_response' => $response,
            'on_hand_after' => $onHandAfter,
            'processed_at' => now(),
            'error_message' => null,
        ]);
        $impact->refresh();
        $this->auditImpact($transaction, $impact, $userId);

        return 'completed';
    }

    private function isThrottle(Throwable $exception): bool
    {
        return $exception instanceof ShopifyRateLimitException
            || str_contains(strtolower($exception->getMessage()), 'throttl')
            || str_contains(strtolower($exception->getMessage()), 'rate limit')
            || str_contains($exception->getMessage(), '429');
    }

    private function isUncertain(Throwable $exception): bool
    {
        return $exception instanceof ShopifyUncertainMutationException
            || str_contains($exception->getMessage(), 'outcome is uncertain')
            || str_contains($exception->getMessage(), 'requires reconciliation');
    }

    private function isRecoverable(Throwable $exception): bool
    {
        $message = strtolower($exception->getMessage());
        foreach (['timed out', 'timeout', 'connection', 'temporarily', '502', '503', '504'] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function clearOverride(ManualStockTransaction $transaction): void
    {
        $transaction->forceFill([
            'inventory_override_authorised' => false,
            'inventory_override_authorised_by' => null,
            'inventory_override_authorised_at' => null,
            'inventory_override_fingerprint' => null,
            'inventory_override_snapshot' => null,
        ])->save();
    }

    private function deductionAudit(ManualStockTransaction $transaction, ManualStockTransactionImpact $impact, ?int $userId, bool $authorised, int $onHandBefore, int $expectedOnHandAfter, ?int $compareAvailable = null): InventoryAuditContext
    {
        return new InventoryAuditContext(
            correlationKey: (string) $impact->idempotency_key,
            workflow: 'manual_stock',
            action: $authorised ? 'manual_deduction_override' : 'manual_deduction',
            actorType: $userId ? 'user' : 'system',
            execution: 'queue',
            userId: $authorised ? ($transaction->inventory_override_authorised_by ?: $userId) : $userId,
            processName: 'Manual stock job',
            explanation: $authorised
                ? 'Insufficient-stock override authorised. Physical stock was confirmed and the full quantity was deducted.'
                : ($transaction->notes ?: ($transaction->transaction_type ?: 'Manual stock deduction')),
            variantId: (int) $impact->variant_id,
            productId: $impact->variant?->product_id ? (int) $impact->variant->product_id : null,
            sku: $impact->sku,
            inventoryItemId: $impact->variant?->shopify_inventory_item_id,
            locationId: $impact->shopify_location_id,
            referenceDocumentUri: "gid://la-cms/ManualStockTransaction/{$transaction->id}/Impact/{$impact->id}",
            relatedType: ManualStockTransactionImpact::class,
            relatedId: (int) $impact->id,
            delta: -1 * (int) $impact->quantity_required,
            inventoryState: 'on_hand',
            quantityBefore: $onHandBefore,
            quantityAfter: $expectedOnHandAfter,
            shopifyReason: 'correction',
            compareAvailable: $compareAvailable,
        );
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function reportedOnHand(array $response): ?int
    {
        $change = collect($response['changes'] ?? [])->first(fn ($row): bool => is_array($row) && ($row['name'] ?? null) === 'on_hand' && array_key_exists('quantityAfterChange', $row));

        return is_array($change) ? (int) $change['quantityAfterChange'] : null;
    }

    private function stackDraft(Product $product): ?NewProductDraft
    {
        return NewProductDraft::query()->whereNotNull('bundle_product_ids')->where(function ($q) use ($product): void {
            if ($product->shopify_id) {
                $q->where('shopify_id', $product->shopify_id);
            } else {
                $q->whereRaw('1 = 0');
            }
            if ($product->handle) {
                $q->orWhere('handle', $product->handle);
            }
            $skus = $product->variants()->whereNotNull('sku')->pluck('sku');
            if ($skus->isNotEmpty()) {
                $q->orWhereIn('sku', $skus);
            }
        })->first();
    }

    /** @return array<int,int> variant id => quantity */
    private function components(NewProductDraft $draft): array
    {
        $qty = collect((array) $draft->bundle_component_quantities)->mapWithKeys(fn ($r) => is_array($r) && (int) ($r['product_id'] ?? 0) > 0 ? [(int) $r['product_id'] => max(1, (int) ($r['quantity'] ?? 1))] : []);
        $result = [];
        foreach ((array) $draft->bundle_product_ids as $productId) {
            $product = Product::query()->find((int) $productId);
            if (! $product) {
                throw new RuntimeException("Stack component product {$productId} was not found.");
            }
            $result[$this->singleVariant($product)->id] = (int) ($qty[(int) $productId] ?? 1);
        }
        if (! $result) {
            throw new RuntimeException("Stack {$draft->title} has no configured components.");
        }

        return $result;
    }

    private function singleVariant(Product $product): Variant
    {
        $variants = $product->variants()->whereNotNull('shopify_inventory_item_id')->get();
        if ($variants->isEmpty()) {
            throw new RuntimeException("{$product->title} has no Shopify inventory item.");
        }
        if ($variants->count() > 1) {
            throw new RuntimeException("{$product->title} matches more than one Shopify inventory item.");
        }

        return $variants->first();
    }

    private function auditImpact(ManualStockTransaction $transaction, ManualStockTransactionImpact $impact, ?int $userId): void
    {
        ChangeLog::create([
            'product_id' => $impact->variant->product_id,
            'changed_by' => $userId,
            'source' => 'manual_stock_transaction',
            'model_type' => ManualStockTransaction::class,
            'model_id' => $transaction->id,
            'field' => 'inventory_on_hand',
            'old_value' => $impact->on_hand_before === null ? null : (string) $impact->on_hand_before,
            'new_value' => $impact->on_hand_after === null ? null : (string) $impact->on_hand_after,
        ]);
    }

    private function auditOverride(ManualStockTransaction $transaction, ManualStockTransactionImpact $impact, ?int $userId): void
    {
        ChangeLog::create([
            'product_id' => $impact->variant?->product_id,
            'changed_by' => $transaction->inventory_override_authorised_by ?: $userId,
            'source' => 'manual_stock_transaction',
            'model_type' => ManualStockTransaction::class,
            'model_id' => $transaction->id,
            'field' => 'insufficient_stock_override',
            'old_value' => null,
            'new_value' => json_encode([
                'manual_stock_transaction_id' => $transaction->id,
                'sku' => $impact->sku,
                'shopify_location_id' => $impact->shopify_location_id,
                'shopify_inventory_before' => [
                    'available' => $impact->available_before,
                    'on_hand' => $impact->on_hand_before,
                ],
                'quantity_deducted' => $impact->quantity_required,
                'expected_inventory_after' => [
                    'available' => $impact->expected_available_after,
                    'on_hand' => $impact->expected_on_hand_after,
                ],
                'actual_inventory_after' => [
                    'available' => $impact->available_after,
                    'on_hand' => $impact->on_hand_after,
                ],
                'insufficient_stock_override_authorised' => true,
                'authorised_by' => $transaction->inventory_override_authorised_by,
                'authorised_at' => $transaction->inventory_override_authorised_at?->toIso8601String(),
            ], JSON_THROW_ON_ERROR),
        ]);
    }

    private function audit(ManualStockTransaction $transaction, ?int $userId, string $field): void
    {
        ChangeLog::create([
            'changed_by' => $userId,
            'source' => 'manual_stock_transaction',
            'model_type' => ManualStockTransaction::class,
            'model_id' => $transaction->id,
            'field' => $field,
            'old_value' => null,
            'new_value' => $transaction->reference_number,
        ]);
    }
}
