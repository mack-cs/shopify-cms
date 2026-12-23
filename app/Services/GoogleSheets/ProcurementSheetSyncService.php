<?php

namespace App\Services\GoogleSheets;

use App\Models\ChangeLog;
use App\Models\ProcurementCollectionConfig;
use App\Models\ProcurementIncomingStock;
use App\Models\Variant;
use App\Services\OperationalProcurementCollectionResolver;
use App\Services\Procurement\ProcurementArchiveFlagSyncService;
use App\Services\ProcurementIncomingStockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ProcurementSheetSyncService
{
    public function __construct(
        private readonly GoogleSheetsClient $sheets,
        private readonly ProcurementSheetSchema $schema,
        private readonly ProcurementIncomingStockService $incomingStock,
        private readonly OperationalProcurementCollectionResolver $collections,
        private readonly ProcurementSheetDatasetBuilder $dataset,
        private readonly ?ProcurementArchiveFlagSyncService $archiveFlags = null,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('google_sheets.enabled', false);
    }

    /** @return array{tabs:int,rows:int,changed:int,ignore_warnings:int,archive_flag_queued:int} */
    public function pullHumanInputs(): array
    {
        if (! $this->enabled()) {
            return ['tabs' => 0, 'rows' => 0, 'changed' => 0, 'ignore_warnings' => 0, 'archive_flag_queued' => 0];
        }
        $variantGroups = Variant::query()->active()->whereNotNull('sku')
            ->whereHas('product', fn ($query) => $query->procurementCatalogEligible())
            ->with('product')->get()
            ->groupBy(fn (Variant $variant): string => strtoupper(trim((string) $variant->sku)));
        $stats = ['tabs' => 0, 'rows' => 0, 'changed' => 0, 'ignore_warnings' => 0, 'archive_flag_queued' => 0];
        $pending = [];
        $ignoreBySku = [];

        foreach ($this->collections->configured() as $collection) {
            $tab = trim((string) $collection->google_sheet_tab_name);
            $values = $this->currentLayoutValues($tab);
            $headers = array_shift($values) ?? [];
            $map = $this->mapForTab($tab, $headers);
            $seen = [];
            foreach ($values as $offset => $row) {
                $sku = strtoupper(trim((string) ($row[$map['sku']] ?? '')));
                if ($sku === '') {
                    continue;
                }
                if (isset($seen[$sku])) {
                    throw new \RuntimeException("Duplicate SKU [{$sku}] in Google Sheet tab [{$tab}].");
                }
                $seen[$sku] = true;
                $matches = $variantGroups->get($sku, collect());
                if ($matches->count() !== 1) {
                    Log::warning('Google Sheet incoming-stock SKU could not be matched uniquely', [
                        'tab' => $tab, 'sku' => $sku, 'matches' => $matches->count(),
                    ]);

                    continue;
                }
                /** @var Variant $variant */
                $variant = $matches->first();
                try {
                    $resolved = $this->collections->resolve($variant->product);
                } catch (\DomainException $exception) {
                    Log::warning($exception->getMessage(), ['tab' => $tab, 'sku' => $sku]);

                    continue;
                }
                if ($resolved->id !== $collection->id) {
                    Log::warning('Google Sheet SKU is in the wrong operational collection tab', [
                        'sku' => $sku, 'tab' => $tab, 'expected_tab' => $resolved->google_sheet_tab_name,
                    ]);

                    continue;
                }

                $ignore = null;
                try {
                    $ignore = $this->incomingStock->tryParseBoolean($row[$map['ignore']] ?? null);
                } catch (ValidationException $exception) {
                    $stats['ignore_warnings']++;
                    Log::warning('Procurement Ignore value was invalid and was preserved from the last valid CMS state.', [
                        'tab' => $tab,
                        'sku' => $sku,
                        'row' => $offset + 2,
                        'raw' => $row[$map['ignore']] ?? null,
                        'error' => $exception->getMessage(),
                    ]);
                }
                if ($ignore === null && trim((string) ($row[$map['ignore']] ?? '')) === '') {
                    $stats['ignore_warnings']++;
                    Log::warning('Procurement Ignore value was blank; preserved last valid CMS state.', [
                        'tab' => $tab,
                        'sku' => $sku,
                        'row' => $offset + 2,
                    ]);
                }
                if ($ignore !== null) {
                    if (isset($ignoreBySku[$sku]) && $ignoreBySku[$sku] !== $ignore) {
                        throw new \RuntimeException(
                            "Conflicting Ignore values for duplicate SKU [{$sku}] across procurement tabs."
                        );
                    }
                    $ignoreBySku[$sku] = $ignore;
                }

                $pending[] = [
                    'variant' => $variant,
                    'workflow' => [
                        'ignore' => $ignore,
                        'quantity_to_order' => $this->incomingStock->normalizeQuantity(
                            $row[$map['quantity_to_order']] ?? null,
                            'quantity_to_order'
                        ),
                    ],
                    'tab' => $tab,
                    'row' => $offset + 2,
                ];
                $stats['rows']++;
            }
            $stats['tabs']++;
        }

        $touchedProductIds = [];
        DB::transaction(function () use ($pending, &$stats, &$touchedProductIds): void {
            foreach ($pending as $item) {
                /** @var Variant $variant */
                $variant = $item['variant'];
                $before = $variant->procurementIncomingStock;
                $previous = $before?->only(['ignore', 'quantity_to_order']) ?? [];
                $this->incomingStock->updateFromSheet(
                    $variant, $item['workflow'], 'google_sheets:'.$item['tab'], $item['row']
                );
                $after = $variant->procurementIncomingStock()->first()?->only(['ignore', 'quantity_to_order']) ?? [];
                if ($before === null || json_encode($previous) !== json_encode($after)) {
                    $stats['changed']++;
                }
                $touchedProductIds[(int) $variant->product_id] = true;
            }
        });

        if ((bool) config('procurement.mark_for_archive_sync_enabled', true) && $touchedProductIds !== []) {
            $archive = $this->archiveFlags ?? app(ProcurementArchiveFlagSyncService::class);
            $stats['archive_flag_queued'] = $archive->refreshProducts(array_keys($touchedProductIds))['queued'];
        }

        $this->publishChangeLogSafely();

        return $stats;
    }

    /** @return array{master_rows:int,brand_rows:int,tabs:int} */
    public function publish(): array
    {
        if (! $this->enabled()) {
            return ['master_rows' => 0, 'brand_rows' => 0, 'tabs' => 0];
        }
        $records = $this->dataset->records();
        if ($records === []) {
            throw new \RuntimeException('Refusing to publish an empty procurement dataset.');
        }
        $staleSkus = collect($records)->where('_prediction_stale', true)->pluck('sku')->values();
        if ($staleSkus->isNotEmpty()) {
            throw new \RuntimeException(
                "Refusing to publish because {$staleSkus->count()} SKU(s) have incoming-stock changes ".
                'that are not included in the latest completed prediction. Run php artisan procurement:run first.'
            );
        }

        $masterTab = trim((string) config('google_sheets.master_tab', 'master-file'));
        $masterValues = $this->currentLayoutValues($masterTab);
        $masterMap = $this->mapForTab($masterTab, array_shift($masterValues) ?? []);
        $brandSheets = [];
        foreach ($this->collections->configured() as $collection) {
            $tab = trim((string) $collection->google_sheet_tab_name);
            $values = $this->currentLayoutValues($tab);
            $headers = $values[0] ?? [];
            $this->mapForTab($tab, $headers);
            $brandSheets[$collection->id] = $values;
        }

        $this->backupBeforePublish($masterTab, $masterValues, $brandSheets);
        $this->sheets->replaceBody($masterTab, $this->masterRowsPreservingHumanInputs($records, $masterValues, $masterMap), count($masterValues));
        $this->formatDateColumns($masterTab, $masterMap);

        $brandRows = 0;
        foreach ($this->collections->configured() as $collection) {
            $desired = collect($records)->where('_collection_id', $collection->id)
                ->keyBy('sku')->all();
            $brandRows += $this->publishBrand($collection, $desired, $brandSheets[$collection->id]);
        }

        $this->publishChangeLogSafely();

        return [
            'master_rows' => count($records), 'brand_rows' => $brandRows,
            'tabs' => $this->collections->configured()->count(),
        ];
    }

    /** Publish live inventory/order fields without requiring a fresh ML prediction. */
    public function publishOperational(
        array $variantIds = [],
        bool $includeHumanInputs = false,
        bool $appendMissing = false,
        array $draftIds = [],
    ): array
    {
        if (! $this->enabled()) {
            return ['rows' => 0, 'tabs' => 0];
        }
        $allRecords = collect($this->dataset->records());
        $records = $allRecords;
        if ($variantIds !== [] || $draftIds !== []) {
            $variantIds = array_map('intval', $variantIds);
            $draftIds = array_map('intval', $draftIds);
            $records = $records->filter(
                fn (array $record): bool => in_array((int) ($record['_variant_id'] ?? 0), $variantIds, true)
                    || in_array((int) ($record['_draft_id'] ?? 0), $draftIds, true)
            );
        }
        $hasTargetIds = $variantIds !== [] || $draftIds !== [];
        $ambiguitySource = ! $hasTargetIds ? $records : $allRecords->whereIn('sku', $records->pluck('sku'));
        $ambiguous = $ambiguitySource->groupBy('sku')->filter(fn ($group) => $group->count() > 1)->keys();
        if ($ambiguous->isNotEmpty()) {
            if ($hasTargetIds) {
                throw new \RuntimeException('Cannot operationally publish duplicate catalog SKU(s): '.$ambiguous->implode(', ').'.');
            }
            Log::warning('Skipping duplicate catalog SKUs during operational procurement Sheet publish', ['skus' => $ambiguous->all()]);
            $records = $records->reject(fn (array $record): bool => $ambiguous->contains($record['sku']));
        }
        $fields = [
            'sibling_shapes', 'bead_color_finish', 'current_cost', 'current_price',
            'current_inventory', 'total_quantity_on_order', 'number_of_wip_orders',
            'next_order_id', 'second_order_id', 'second_eta',
            'predicted_runout_date_after_replenishment',
            'projected_stock_before_second_eta', 'between_orders_stock_gap_status',
            'projected_inventory_position', 'predicted_runout_date',
            'replenishment_date', 'stock_gap_status', 'additional_order_required',
            'action_required', 'action_reason', 'current_on_hand_inventory', 'last_updated',
        ];
        if ($includeHumanInputs) {
            $fields[] = 'quantity_to_order';
        }
        $tabs = [[
            'name' => trim((string) config('google_sheets.master_tab', 'master-file')),
            'collection_id' => null,
        ]];
        foreach ($this->collections->configured() as $collection) {
            $tabs[] = ['name' => trim((string) $collection->google_sheet_tab_name), 'collection_id' => $collection->id];
        }
        $updated = 0;
        foreach ($tabs as $tabConfig) {
            $tab = $tabConfig['name'];
            $recordsBySku = $records->keyBy('sku');
            $values = $this->currentLayoutValues($tab);
            $map = $this->mapForTab($tab, array_shift($values) ?? []);
            $rows = [];
            foreach ($values as $offset => $row) {
                $sku = strtoupper(trim((string) ($row[$map['sku']] ?? '')));
                if ($sku === '' || ! $recordsBySku->has($sku)) {
                    continue;
                }
                if (isset($rows[$sku])) {
                    throw new \RuntimeException("Duplicate SKU [{$sku}] in Google Sheet tab [{$tab}].");
                }
                $rows[$sku] = $offset + 2;
            }
            $updates = [];
            $append = [];
            foreach ($records as $record) {
                $rowNumber = $rows[$record['sku']] ?? null;
                $belongsOnTab = $tabConfig['collection_id'] === null
                    || (int) ($record['_collection_id'] ?? 0) === (int) $tabConfig['collection_id'];
                if ($rowNumber === null) {
                    if ($appendMissing && $belongsOnTab) {
                        $append[] = $this->orderedRow($record, $map);
                        $updated++;
                    }

                    continue;
                }
                foreach ($fields as $field) {
                    $column = $this->schema->columnName($map[$field]);
                    $updates[] = ['range' => $this->sheets->range($tab, $column.$rowNumber), 'values' => [[$this->cell($record[$field] ?? null)]]];
                }
                $updated++;
            }
            $this->sheets->batchUpdateValues($updates);
            $this->sheets->append($tab, $append);
            $this->formatDateColumns($tab, $map);
        }
        $this->publishChangeLogSafely();

        return ['rows' => $updated, 'tabs' => count($tabs)];
    }

    /** @return array<int,array{sku:string,new_price:string,new_cost:string,tab:string,row:int}> */
    public function newPriceInputs(): array
    {
        if (! $this->enabled()) {
            return [];
        }

        $inputs = [];
        foreach ($this->sheetTabs() as $tab) {
            $values = $this->currentLayoutValues($tab);
            $map = $this->mapForTab($tab, array_shift($values) ?? []);
            $seen = [];
            foreach ($values as $offset => $row) {
                $sku = strtoupper(trim((string) ($row[$map['sku']] ?? '')));
                $newCost = trim((string) ($row[$map['new_cost']] ?? ''));
                $newPrice = trim((string) ($row[$map['new_price']] ?? ''));
                if ($sku === '' || ($newPrice === '' && $newCost === '')) {
                    continue;
                }
                if (isset($seen[$sku])) {
                    throw new \RuntimeException("Duplicate SKU [{$sku}] in Google Sheet tab [{$tab}].");
                }
                $seen[$sku] = true;
                $inputs[] = [
                    'sku' => $sku,
                    'new_price' => $newPrice,
                    'new_cost' => $newCost,
                    'tab' => $tab,
                    'row' => $offset + 2,
                ];
            }
        }

        return $inputs;
    }

    /** @param array<string,array<string,mixed>> $updatesBySku */
    public function updateConfirmedRows(array $updatesBySku): int
    {
        if (! $this->enabled() || $updatesBySku === []) {
            return 0;
        }

        $normalized = collect($updatesBySku)->mapWithKeys(
            fn (array $updates, string $sku): array => [strtoupper(trim($sku)) => $updates]
        );
        $updated = 0;
        foreach ($this->sheetTabs() as $tab) {
            $values = $this->currentLayoutValues($tab);
            $map = $this->mapForTab($tab, array_shift($values) ?? []);
            $sheetUpdates = [];
            foreach ($values as $offset => $row) {
                $sku = strtoupper(trim((string) ($row[$map['sku']] ?? '')));
                if ($sku === '' || ! $normalized->has($sku)) {
                    continue;
                }
                foreach ($normalized->get($sku) as $field => $value) {
                    if (! array_key_exists($field, $map)) {
                        continue;
                    }
                    $column = $this->schema->columnName($map[$field]);
                    $sheetUpdates[] = [
                        'range' => $this->sheets->range($tab, $column.($offset + 2)),
                        'values' => [[$this->cell($value)]],
                    ];
                }
                $updated++;
            }
            $this->sheets->batchUpdateValues($sheetUpdates);
        }

        return $updated;
    }

    private function publishChangeLog(): void
    {
        $tab = trim((string) config('google_sheets.change_log_tab', 'Change Log'));
        $this->sheets->ensureTab($tab);
        $existing = $this->sheets->values($tab);
        $logs = ChangeLog::query()
            ->where('model_type', ProcurementIncomingStock::class)
            ->with(['changedBy:id,name', 'product:id,title'])
            ->latest('id')
            ->limit(5000)
            ->get();
        $skus = ProcurementIncomingStock::query()
            ->whereIn('id', $logs->pluck('model_id')->filter())
            ->pluck('sku', 'id');
        $rows = $logs->map(fn (ChangeLog $log): array => [
            $log->created_at?->format('d/m/Y H:i'),
            $skus[$log->model_id] ?? '',
            $log->product?->title ?? '',
            $log->field,
            $log->old_value,
            $log->new_value,
            $log->changedBy?->name ?? (str_starts_with((string) $log->source, 'google_sheets:') ? 'Google Sheets' : 'System'),
            $log->source,
            $log->id,
        ])->all();
        $values = [[
            'Changed At', 'SKU', 'Product', 'Field', 'Old Value', 'New Value',
            'Changed By', 'Source', 'CMS Log ID',
        ], ...$rows];

        $this->sheets->replaceAll($tab, $values, count($existing), count($existing[0] ?? []));
    }

    private function publishChangeLogSafely(): void
    {
        try {
            $this->publishChangeLog();
        } catch (\Throwable $exception) {
            Log::warning('Procurement Change Log Sheet could not be refreshed; CMS audit records remain available.', [
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /** @param array<string,int> $map */
    private function formatDateColumns(string $tab, array $map): void
    {
        $this->sheets->formatDateColumns($tab, [
            $map['second_eta'], $map['predicted_runout_date_after_replenishment'],
            $map['predicted_runout_date'], $map['replenishment_date'],
        ], [$map['last_updated']]);
    }

    /** @param array<string,array<string,mixed>> $desired */
    private function publishBrand(ProcurementCollectionConfig $collection, array $desired, array $values): int
    {
        $tab = trim((string) $collection->google_sheet_tab_name);
        $headers = array_shift($values) ?? [];
        $map = $this->mapForTab($tab, $headers);
        $existing = [];
        foreach ($values as $offset => $row) {
            $sku = strtoupper(trim((string) ($row[$map['sku']] ?? '')));
            if ($sku === '') {
                continue;
            }
            if (isset($existing[$sku])) {
                throw new \RuntimeException("Duplicate SKU [{$sku}] in Google Sheet tab [{$tab}].");
            }
            $existing[$sku] = $offset + 2;
        }

        $updates = [];
        $append = [];
        foreach ($desired as $sku => $record) {
            if (! isset($existing[$sku])) {
                $append[] = $this->orderedRow($record, $map);

                continue;
            }
            foreach (ProcurementSheetSchema::FIELDS as $field => $header) {
                if (in_array($field, ProcurementSheetSchema::HUMAN_OWNED_FIELDS, true)) {
                    continue;
                }
                $column = $this->schema->columnName($map[$field]);
                $updates[] = [
                    'range' => $this->sheets->range($tab, $column.$existing[$sku]),
                    'values' => [[$this->cell($record[$field] ?? null)]],
                ];
            }
        }
        $this->sheets->batchUpdateValues($updates);
        $this->sheets->append($tab, $append);
        $this->formatDateColumns($tab, $map);
        $staleRows = [];
        foreach ($existing as $sku => $row) {
            if (! isset($desired[$sku])) {
                $outstanding = ProcurementIncomingStock::query()
                    ->where('sku', $sku)->sum('total_quantity_on_order');
                if ($outstanding > 0) {
                    Log::warning('Removing an inactive procurement Sheet row with outstanding incoming stock retained in Laravel', [
                        'tab' => $tab, 'sku' => $sku, 'total_quantity_on_order' => $outstanding,
                    ]);
                }
                $staleRows[] = $row;
            }
        }
        $this->sheets->deleteRows($tab, $staleRows);

        return count($desired);
    }

    /** @param array<int,array<string,mixed>> $records @param array<int,array<int,mixed>> $masterValues @param array<string,int> $map */
    private function masterRowsPreservingHumanInputs(array $records, array $masterValues, array $map): array
    {
        $existing = [];
        foreach ($masterValues as $row) {
            $sku = strtoupper(trim((string) ($row[$map['sku']] ?? '')));
            if ($sku !== '') {
                $existing[$sku] = $row;
            }
        }

        return array_map(function (array $record) use ($existing, $map): array {
            $row = $this->orderedRow($record, $map);
            $sku = strtoupper(trim((string) ($record['sku'] ?? '')));
            foreach (ProcurementSheetSchema::HUMAN_OWNED_FIELDS as $field) {
                if (isset($map[$field]) && isset($existing[$sku])) {
                    $row[$map[$field]] = $existing[$sku][$map[$field]] ?? '';
                }
            }

            return $row;
        }, $records);
    }

    /** @param array<string,mixed> $record @param array<string,int> $map */
    private function orderedRow(array $record, array $map): array
    {
        $row = array_fill(0, max($map) + 1, '');
        foreach ($map as $field => $index) {
            $row[$index] = $this->cell($record[$field] ?? null);
        }

        return $row;
    }

    private function cell(mixed $value): mixed
    {
        if (is_bool($value)) {
            return $value ? 'TRUE' : 'FALSE';
        }

        return $value ?? '';
    }

    /** @param array<int,mixed> $headers @return array<string,int> */
    private function mapForTab(string $tab, array $headers): array
    {
        try {
            return $this->schema->map($headers);
        } catch (\RuntimeException $exception) {
            throw new \RuntimeException(
                "Google Sheet tab [{$tab}] has an invalid header row: {$exception->getMessage()}",
                previous: $exception,
            );
        }
    }

    /** @return array<int,array<int,mixed>> */
    private function currentLayoutValues(string $tab): array
    {
        $values = $this->sheets->values($tab);
        if ($this->schema->isCurrentLayout($values[0] ?? [])) {
            return $values;
        }

        $upgraded = $this->schema->upgradeLayout($values);
        $name = now()->format('Y-m-d_His_u').'_layout_'.Str::slug($tab).'_'.Str::uuid().'.json';
        $backedUp = Storage::disk('local')->put(
            'procurement-sheet-backups/'.$name,
            json_encode(['captured_at' => now()->toIso8601String(), 'tabs' => [$tab => $values]], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)
        );
        if (! $backedUp) {
            throw new \RuntimeException("Could not back up Google Sheet tab [{$tab}]; layout update was cancelled.");
        }
        $this->sheets->replaceAll($tab, $upgraded, count($values), count($values[0] ?? []));

        return $upgraded;
    }

    /** @return array<int,string> */
    private function sheetTabs(): array
    {
        return array_values(array_unique(array_filter([
            trim((string) config('google_sheets.master_tab', 'master-file')),
            ...$this->collections->configured()
                ->pluck('google_sheet_tab_name')
                ->map(fn (mixed $tab): string => trim((string) $tab))
                ->all(),
        ])));
    }

    /** @param array<int,array<int,mixed>> $masterValues @param array<int,array<int,array<int,mixed>>> $brandSheets */
    private function backupBeforePublish(string $masterTab, array $masterValues, array $brandSheets): void
    {
        $tabs = [$masterTab => $masterValues];
        foreach ($this->collections->configured() as $collection) {
            $tabs[$collection->google_sheet_tab_name] = $brandSheets[$collection->id] ?? [];
        }
        $name = now()->format('Y-m-d_His_u').'_'.Str::uuid().'.json';
        $backedUp = Storage::disk('local')->put(
            'procurement-sheet-backups/'.$name,
            json_encode(['captured_at' => now()->toIso8601String(), 'tabs' => $tabs], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)
        );
        if (! $backedUp) {
            throw new \RuntimeException('Could not back up the procurement Google Sheets; publish was cancelled.');
        }
    }
}
