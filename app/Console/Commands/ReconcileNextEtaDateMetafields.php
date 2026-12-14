<?php

namespace App\Console\Commands;

use App\Services\Procurement\NextEtaDateSyncService;
use Illuminate\Console\Command;

final class ReconcileNextEtaDateMetafields extends Command
{
    protected $signature = 'procurement:reconcile-next-eta-date
        {--execute : Write calculated dates to Shopify. Refuses while next-ETA sync is disabled.}
        {--dry-run : Read Shopify and print differences without writing}
        {--force : Rewrite even when Shopify already matches the calculated date}
        {--queue-retries : Queue pending or failed retries instead of reconciling from procurement lines}
        {--limit= : Maximum number of products to examine}
        {--product= : Limit to a single CMS product ID}
        {--catalog : Also compare products that have never had a supplier-order line}';

    protected $description = 'Compare Shopify custom.next_eta_date with the procurement ledger and correct mismatches.';

    public function handle(NextEtaDateSyncService $sync): int
    {
        $limit = $this->option('limit');
        $limit = $limit === null || $limit === '' ? null : max(1, (int) $limit);
        $productId = $this->option('product');
        $productId = $productId === null || $productId === '' ? null : (int) $productId;
        $execute = (bool) $this->option('execute') && ! (bool) $this->option('dry-run');

        if ($this->option('queue-retries')) {
            if (! $sync->enabled()) {
                $this->error('Next ETA Shopify sync is disabled. Set PROCUREMENT_NEXT_ETA_SYNC_ENABLED=true after the dry-run has been reviewed.');

                return self::FAILURE;
            }
            $result = $sync->retryPending(queue: true, limit: $limit);
            $this->info("Queued {$result['queued']} pending/failed next ETA sync job(s).");

            return self::SUCCESS;
        }

        if ($execute && ! $sync->enabled()) {
            $this->error('Next ETA Shopify sync is disabled. Dry-run remains available. Set PROCUREMENT_NEXT_ETA_SYNC_ENABLED=true only after the dry-run has been reviewed.');

            return self::FAILURE;
        }

        if ($execute) {
            $this->warn('Live Shopify metafield writes are enabled for this run.');
            if (! $this->confirm('Continue reconciling next_eta_date against Shopify?', false)) {
                $this->info('Aborted.');

                return self::SUCCESS;
            }
        }

        $summary = $sync->reconcile(
            dryRun: ! $execute,
            limit: $limit,
            productId: $productId,
            force: (bool) $this->option('force'),
            includeCatalog: (bool) $this->option('catalog'),
        );

        $mode = $execute ? 'Executed' : 'Dry-run';
        $this->info("{$mode} next ETA date reconciliation. Shopify writes ".($execute ? 'ran.' : 'were not sent.'));
        $this->line("Examined: {$summary['examined']}");
        $this->line("In scope: {$summary['in_scope']}");
        $this->line("Out of scope (stacks and multi-bead products, left unchanged): {$summary['out_of_scope']}");
        $this->line("Would update: {$summary['would_update']}");
        $this->line("Updated: {$summary['updated']}");
        $this->line("Cleared: {$summary['cleared']}");
        $this->line("Skipped: {$summary['skipped']}");
        $this->line("Unmapped: {$summary['unmapped']}");
        $this->line("Failed: {$summary['failed']}");

        foreach ($summary['mismatches'] as $mismatch) {
            $remote = $mismatch['remote'] ?? 'blank';
            $calculated = $mismatch['calculated'] ?? 'blank';
            $this->line("- product {$mismatch['product_id']} ({$mismatch['sku']}): Shopify [{$remote}] procurement [{$calculated}] {$mismatch['action']}");
        }

        return $summary['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
