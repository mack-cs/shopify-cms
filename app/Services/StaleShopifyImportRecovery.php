<?php

namespace App\Services;

use App\Jobs\ShopifySyncJob;
use App\Models\Import;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class StaleShopifyImportRecovery
{
    public function recoverAbandoned(): int
    {
        $recovered = 0;
        foreach (Import::query()->where('status', 'processing')->orderBy('id')->get() as $import) {
            if ($this->recover($import)) {
                $recovered++;
            }
        }

        return $recovered;
    }

    public function recover(Import $import): bool
    {
        if ($import->status !== 'processing') {
            return false;
        }
        if ($this->syncJobIsActive($import)) {
            return false;
        }
        if (! $this->isAbandoned($import)) {
            return false;
        }

        $import->forceFill(['status' => 'failed'])->save();

        return true;
    }

    public function syncJobIsActive(Import $import): bool
    {
        if (! Schema::hasTable('jobs')) {
            return false;
        }

        foreach (DB::table('jobs')->orderBy('id')->get(['payload', 'reserved_at']) as $job) {
            if ($this->payloadIsSyncJobForImport((string) $job->payload, (int) $import->id)) {
                return true;
            }
        }

        return false;
    }

    private function isAbandoned(Import $import): bool
    {
        if ($this->failedSyncJobExists($import)) {
            return true;
        }

        $timeout = (new ShopifySyncJob(0))->timeout;
        $updatedAt = $import->updated_at ?? $import->created_at;
        if ($updatedAt === null) {
            return true;
        }

        return $updatedAt->lte(now()->subSeconds(max(60, $timeout)));
    }

    private function failedSyncJobExists(Import $import): bool
    {
        if (! Schema::hasTable('failed_jobs')) {
            return false;
        }

        foreach (DB::table('failed_jobs')->orderByDesc('id')->limit(100)->get(['payload']) as $job) {
            if ($this->payloadIsSyncJobForImport((string) $job->payload, (int) $import->id)) {
                return true;
            }
        }

        return false;
    }

    private function payloadIsSyncJobForImport(string $payload, int $importId): bool
    {
        $decoded = json_decode($payload, true);
        if (! is_array($decoded) || ($decoded['displayName'] ?? null) !== ShopifySyncJob::class) {
            return false;
        }

        $command = @unserialize((string) data_get($decoded, 'data.command', ''));
        if (! $command instanceof ShopifySyncJob) {
            return false;
        }

        $property = new \ReflectionProperty(ShopifySyncJob::class, 'importId');

        return (int) $property->getValue($command) === $importId;
    }
}
