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
        return $this->keyForVersion($variant, $payload, $batch, (int) $variant->inventory_write_version);
    }

    private function keyForVersion(Variant $variant, array $payload, ?string $batch, int $version): string
    {
        return hash('sha256', json_encode([$variant->id, $batch, $payload, $version]));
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

        $recoveries = [];
        foreach ($started as $intent) {
            $batch = $this->stackBatch($variant, $intent);
            if ($batch === null) {
                return 'manual_review';
            }
            // Legacy tracked writes targeted on-hand at one location. The live
            // available-stock snapshot cannot confirm that older physical count.
            $applied = ($batch === 'stack_sellability_live' || !$intent->payload['tracked'])
                && $observedTarget && $observedTracked === $intent->payload['tracked'];
            $recoveries[$intent->id] = $applied ? 'confirmed' : 'superseded';
        }

        // Before issuing a conflicting write, wait out a full writer lease measured
        // from the last persisted attempt or failure, even when a worker crashed.
        $cutoff = now()->subSeconds(InventoryPendingPushCancellation::LOCK_SECONDS);
        if (($started->count() > 1 || in_array('superseded', $recoveries, true) || !$matchesExpected)
            && $started->contains(fn (InventoryWriteIntent $intent): bool => $intent->updated_at->gt($cutoff))) {
            return 'awaiting_recovery';
        }

        DB::transaction(function () use ($recoveries): void {
            foreach ($recoveries as $id => $status) {
                InventoryWriteIntent::whereKey($id)->where('status', 'started')->update(['status' => $status]);
            }
        });
        logger()->info('Recovered Shopify stack inventory write intents', [
            'variant_id' => $variant->id, 'intent_statuses' => $recoveries,
            'observed_tracked' => $observedTracked, 'matches_expected' => $matchesExpected,
        ]);

        return in_array('superseded', $recoveries, true) ? 'superseded' : 'confirmed';
    }

    private function stackBatch(Variant $variant, InventoryWriteIntent $intent): ?string
    {
        $stored = $intent->payload;
        $tracked = $stored['tracked'] ?? null;
        if (!is_bool($tracked) || !array_key_exists('target', $stored) || !array_key_exists('location', $stored)
            || ($tracked ? $stored['target'] !== 0 : !in_array($stored['target'], [0, null], true))) {
            return null;
        }
        $payload = ['tracked' => $tracked, 'target' => $stored['target'], 'location' => $stored['location']];
        $batch = $stored['stack_batch'] ?? null;
        $version = $stored['stack_write_version'] ?? null;
        if ($batch !== null || $version !== null) {
            return is_string($batch) && $this->isStackBatch($batch) && is_int($version)
                && $intent->intent_key === $this->keyForVersion($variant, $payload, $batch, $version) ? $batch : null;
        }

        // Only the live stack writer added this marker, after claiming its intent.
        if (($stored['workflow'] ?? null) === 'stack_sellability_live' && $payload['location'] === null) {
            return 'stack_sellability_live';
        }

        // Old rows have only a hash. Match known batch keys exactly within a
        // bounded search of early and recent versions and pre-dispatch queue timestamps.
        $current = (int) $variant->inventory_write_version;
        $versions = array_unique([
            ...range($current, max(0, $current - 16)),
            ...range(0, min(16, $current)),
        ]);
        $batches = ['stack_sellability_live', 'stack_sellability_retry'];
        if ($intent->created_at !== null) {
            // Queue batch names use the application time zone, even when the
            // persisted timestamp is presented as UTC.
            $created = $intent->created_at->toImmutable()->setTimezone(config('app.timezone'));
            for ($seconds = 0; $seconds <= 900; $seconds++) {
                $batches[] = 'stack_sellability_'.$created->subSeconds($seconds)->format('YmdHis');
            }
        }
        foreach ($batches as $candidate) {
            foreach ($versions as $version) {
                if ($intent->intent_key === $this->keyForVersion($variant, $payload, $candidate, $version)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    private function isStackBatch(string $batch): bool
    {
        return in_array($batch, ['stack_sellability_live', 'stack_sellability_retry'], true)
            || preg_match('/^stack_sellability_\d{14}$/D', $batch) === 1;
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

            if ($batch !== null && $this->isStackBatch($batch)) {
                $payload['stack_batch'] = $batch;
                $payload['stack_write_version'] = (int) $variant->inventory_write_version;
            }

            return InventoryWriteIntent::updateOrCreate(['intent_key' => $key], [
                'variant_id' => $variant->id, 'payload' => $payload, 'status' => 'started', 'error' => null,
            ]);
        });
    }
}
