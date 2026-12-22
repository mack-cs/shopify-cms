<?php

namespace App\Jobs;

use App\Models\NewProductDraft;
use App\Models\Import;
use App\Services\AdminNotification;
use App\Services\AsyncJobStateService;
use App\Services\AwsSecretService;
use App\Services\NewProductDraftProductSync;
use App\Services\NewProductDraftShopifyCreator;
use App\Services\Shopify\ShopifyProductVariantMapping;
use App\Services\ShopifyApiImporter;
use App\Services\StaleShopifyImportRecovery;
use App\Jobs\ShopifySyncJob;
use Filament\Notifications\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class NewProductDraftShopifyCreateJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;

    /**
     * @param array<int, int> $draftIds
     */
    public function __construct(
        private readonly array $draftIds,
        private readonly int $userId,
        private readonly array $approvalVersions = [],
    ) {
    }

    public function handle(
        NewProductDraftShopifyCreator $creator,
        ShopifyApiImporter $importer,
        NewProductDraftProductSync $draftProductSync,
        ShopifyProductVariantMapping $variantMapping,
        StaleShopifyImportRecovery $staleImports,
    ): void
    {
        try {
            set_time_limit(0);

            $drafts = NewProductDraft::whereIn('id', $this->draftIds)->get();
            if (\App\Services\StyleEditSelection::enabled()) {
                $versions = $this->approvalVersions ?? [];
                $drafts = $drafts->filter(fn (NewProductDraft $draft): bool => (int) $draft->approval_version === ($versions[$draft->id] ?? null));
                if ($drafts->isEmpty()) {
                    throw new \RuntimeException('Selected drafts changed or were queued before Style Edit. Review and queue the current drafts again.');
                }
            }
            if ($drafts->isEmpty()) {
                return;
            }

            $result = $creator->createApprovedDrafts($drafts);

            if (!empty($result['failures'])) {
                Log::warning('New product draft Shopify create failures.', [
                    'count' => count($result['failures']),
                    'failures' => $result['failures'],
                ]);
            }
            if (!empty($result['warnings'])) {
                Log::warning('New product draft Shopify create warnings.', [
                    'count' => count($result['warnings']),
                    'warnings' => $result['warnings'],
                ]);
            }

            $localSyncSummary = [
                'updated' => 0,
                'created' => 0,
            ];

            if ($result['created'] > 0) {
                $createdDrafts = NewProductDraft::query()
                    ->whereIn('id', $this->draftIds)
                    ->get();
                $localSyncSummary = $draftProductSync->syncApprovedDrafts($createdDrafts);
                $variantMapping->refreshCreatedProducts($createdDrafts);
            }

            $parts = [];
            if ($result['created'] > 0) {
                $parts[] = "Created {$result['created']}.";
            }
            if (($localSyncSummary['created'] ?? 0) > 0 || ($localSyncSummary['updated'] ?? 0) > 0) {
                $parts[] = 'Updated local Products: '
                    . (($localSyncSummary['created'] ?? 0) + ($localSyncSummary['updated'] ?? 0))
                    . '.';
            }
            if ($result['skipped_has_handle'] > 0) {
                $parts[] = "Already has handle: {$result['skipped_has_handle']}.";
            }
            if ($result['skipped_not_approved'] > 0) {
                $parts[] = "Not approved: {$result['skipped_not_approved']}.";
            }
            if (($result['skipped_has_errors'] ?? 0) > 0) {
                $parts[] = "Blocked by errors: {$result['skipped_has_errors']}.";
            }
            if (($result['skipped_missing_complementary'] ?? 0) > 0) {
                $parts[] = "Missing complementary products: {$result['skipped_missing_complementary']}.";
            }
            if ($result['failed'] > 0) {
                $parts[] = "Failed: {$result['failed']}.";
            }

            $failureSummary = null;
            if (!empty($result['failures'])) {
                $lines = array_slice($result['failures'], 0, 5);
                $failureSummary = collect($lines)
                    ->map(function (array $failure): string {
                        $label = $failure['title'] ?? ('Draft #' . ($failure['id'] ?? 'unknown'));
                        $details = $failure['details'] ? " ({$failure['details']})" : '';
                        return "{$label}: {$failure['reason']}{$details}";
                    })
                    ->implode(' | ');
            }

            $syncQueued = false;
            if ($result['created'] > 0) {
                $hasCredentials = config('services.shopify.shop') && app(AwsSecretService::class)->hasShopifyToken();
                $staleImports->recoverAbandoned();
                $current = Import::where('is_current', true)->first();
                $syncAlreadyRunning = $current && $current->status === 'processing' && $staleImports->syncJobIsActive($current);

                if ($hasCredentials && !$syncAlreadyRunning) {
                    $import = $importer->createOrReuseCurrentImport($this->userId);
                    ShopifySyncJob::dispatch($import->id);
                    $syncQueued = true;
                }
            }

            $bodyParts = [];
            $bodyParts[] = $parts ? implode(' ', $parts) : 'No drafts were created.';
            if ($syncQueued) {
                $bodyParts[] = 'Sync queued to refresh Products.';
            }
            if ($failureSummary !== null) {
                $bodyParts[] = $failureSummary;
            }
            $body = implode(' ', $bodyParts);

            AdminNotification::sendToUserId(
                Notification::make()
                    ->title('Shopify create complete')
                    ->body($body)
                    ->when($result['failed'] > 0, fn (Notification $n) => $n->warning())
                    ->when($result['failed'] === 0, fn (Notification $n) => $n->success()),
                $this->userId
            );
        } catch (\Throwable $e) {
            Log::error('New product draft Shopify create job failed.', [
                'error' => $e->getMessage(),
                'draft_ids' => $this->draftIds,
            ]);

            AdminNotification::sendToUserId(
                Notification::make()
                    ->title('Shopify create failed')
                    ->body($e->getMessage())
                    ->danger(),
                $this->userId
            );

            throw $e;
        } finally {
            app(AsyncJobStateService::class)->markFinished(AsyncJobStateService::NEW_PRODUCT_SHOPIFY_CREATE);
        }
    }
}
