<?php

namespace App\Services;

use App\Models\InventoryPushCancellation;
use App\Models\InventoryWriteIntent;
use App\Models\Variant;
use Illuminate\Support\Facades\DB;

final class InventoryWriteIntents
{
    public function key(Variant $variant, array $payload, ?string $batch): string
    {
        return hash('sha256', json_encode([$variant->id, $batch, $payload, (int) $variant->inventory_write_version]));
    }

    public function uncertainOutcome(Variant $variant): bool
    {
        return InventoryWriteIntent::query()
            ->where('variant_id', $variant->id)
            ->where('status', 'started')
            ->exists();
    }

    /** The caller holds the variant inventory lock and has read fresh Shopify and component state. */
    public function recoverStackInventory(Variant $variant, bool $observedTracked, bool $observedTarget, bool $matchesExpected): string
    {
        $started = InventoryWriteIntent::where('variant_id', $variant->id)->where('status', 'started')->get();
        if ($started->isEmpty()) {
            return 'none';
        }

        if ($started->count() !== 1) {
            return 'manual_review';
        }
        $intent = $started->first();
        $tracked = $intent->payload['tracked'] ?? null;
        $payload = ['tracked' => $tracked, 'target' => $tracked ? 0 : null, 'location' => null];
        if (! is_bool($tracked) || $intent->intent_key !== $this->key($variant, $payload, 'stack_sellability_live')) {
            return 'manual_review';
        }

        $applied = $observedTarget && $observedTracked === $tracked;
        // Before issuing a conflicting write, wait out a full writer lease measured
        // from the last persisted attempt or failure, even when a worker crashed.
        if ((! $applied || ! $matchesExpected)
            && $intent->updated_at->gt(now()->subSeconds(InventoryPendingPushCancellation::LOCK_SECONDS))) {
            return 'awaiting_recovery';
        }

        $status = $applied ? 'confirmed' : 'superseded';
        InventoryWriteIntent::whereKey($intent->id)->where('status', 'started')->update(['status' => $status]);
        logger()->info('Recovered Shopify stack inventory write intent', [
            'variant_id' => $variant->id, 'intent_id' => $intent->id, 'status' => $status,
            'observed_tracked' => $observedTracked, 'matches_expected' => $matchesExpected,
        ]);

        return $status;
    }

    public function recordStackMutation(InventoryWriteIntent $intent, string $operation, array $request): void
    {
        $intent->update(['payload' => array_merge($intent->payload, [
            'workflow' => 'stack_sellability_live', 'last_operation' => $operation, 'last_request' => $request,
        ])]);
        logger()->info('Dispatching Shopify stack inventory mutation', [
            'intent_id' => $intent->id, 'variant_id' => $intent->variant_id, 'operation' => $operation, 'request' => $request,
        ]);
    }

    public function claim(Variant $variant, array $payload, ?string $batch): InventoryWriteIntent
    {
        if (InventoryPushCancellation::blocks($variant->id, $batch)) {
            throw new \RuntimeException('This pending inventory push was cancelled by a Super Admin. Submit a new adjustment to change Shopify.');
        }

        return DB::transaction(function () use ($variant, $payload, $batch) {
            $current = Variant::whereKey($variant->id)->lockForUpdate()->firstOrFail();
            if ((int) $current->inventory_write_version !== (int) $variant->inventory_write_version) {
                throw new \RuntimeException('Inventory intent changed before dispatch. Review the current version.');
            }
            $key = $this->key($variant, $payload, $batch);
            $existing = InventoryWriteIntent::where('intent_key', $key)->first();
            if (InventoryWriteIntent::where('variant_id', $variant->id)->where('status', 'started')->exists()) {
                throw new \RuntimeException('An inventory mutation has an uncertain outcome. Operator reconciliation is required; automatic replay is blocked.');
            }
            if ($existing?->status === 'confirmed') {
                return $existing;
            }

            return InventoryWriteIntent::updateOrCreate(['intent_key' => $key], [
                'variant_id' => $variant->id, 'payload' => $payload, 'status' => 'started', 'error' => null,
            ]);
        });
    }
}
