<?php

namespace App\Services\GoogleSheets;

use App\Models\ProcurementSupplierReceipt;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final class IncomingStockTrackerSync
{
    public function __construct(private readonly GoogleSheetsClient $sheets) {}

    public function sync(ProcurementSupplierReceipt $receipt): void
    {
        $sheet = trim((string) config('google_sheets.incoming_stock_tracker_spreadsheet_id'));
        $tab = trim((string) config('google_sheets.incoming_stock_tracker_tab'));
        $sku = trim((string) $receipt->line?->sku);
        $order = trim((string) $receipt->line?->order?->order_number);
        if ($sheet === '' || $tab === '') {
            throw new RuntimeException('Incoming stock tracker spreadsheet ID and worksheet are required.');
        }
        if ($sku === '' || $order === '') {
            $this->block($receipt, 'The CMS supplier order number or SKU is missing.');

            return;
        }

        $key = hash('sha256', json_encode([$sheet, $tab, $sku, $order], JSON_THROW_ON_ERROR));
        $lock = Cache::store('database')->lock('incoming-stock-tracker:'.$key, 660);
        $lock->block(5, function () use ($receipt, $sheet, $tab, $sku, $order, $lock): void {
            $receipt->refresh();
            if (! in_array($receipt->incoming_tracker_status, ['pending', 'retrying'], true)
                || $receipt->status !== 'succeeded' || $receipt->post_process_status !== 'completed') {
                return;
            }

            $receipts = ProcurementSupplierReceipt::query()
                ->whereHas('line', fn ($query) => $query
                    ->where('supplier_order_id', $receipt->line->supplier_order_id)->where('sku', $receipt->line->sku))
                ->where('status', 'succeeded')
                ->where('post_process_status', 'completed')
                ->orderBy('processed_at')->orderBy('id')->get();
            if ($receipts->contains(fn ($entry) => blank($entry->grv_number) || $entry->processed_at === null)) {
                $this->block($receipt, 'A completed receipt for this SKU and order has no GRV number or capture date.');

                return;
            }

            $grvs = $receipts->pluck('grv_number')->unique()->values()->all();
            $userIds = $receipts->map(fn ($entry) => data_get($entry->receiving_authorization, 'actor_id') ?: $entry->created_by);
            $names = User::query()->whereIn('id', $userIds->filter()->unique()->values())->pluck('name', 'id');
            $users = $userIds->map(fn ($id) => $id ? ($names[$id] ?? 'CMS user #'.$id) : 'System')->unique();
            $latest = $receipts->last();
            $date = $latest->processed_at->copy()->setTimezone(config('google_sheets.timezone'))->toDateString();
            $line = $receipt->line;
            $cancelled = $line->status === 'cancelled';
            $outstanding = $line->quantity_outstanding;
            $complete = $line->status === 'completed' || $outstanding === 0;
            $orderStatus = $cancelled ? 'Cancelled' : ($complete ? 'Complete' : 'Part');
            $values = [
                'H:I' => [$orderStatus, $orderStatus === 'Part' ? $outstanding : ''],
                'J:N' => ['STOCK RECEIVED', $users->implode(', '), implode(', ', $grvs), $date, (int) $receipts->sum('quantity_received')],
                'P:Q' => [$orderStatus === 'Part' ? 'Open' : 'Closed', $orderStatus === 'Part' ? 'Open' : $orderStatus],
            ];

            $matches = $this->matches($sheet, $tab, $sku, $order);
            if (count($matches) !== 1) {
                $this->block($receipt, count($matches) === 0 ? 'No matching SKU and Order ID row.' : 'Multiple rows match the SKU and Order ID.');

                return;
            }

            $row = array_key_first($matches);
            $current = $matches[$row];
            $existingGrvs = preg_split('/\s*,\s*/', trim((string) $current['J:N'][2]), -1, PREG_SPLIT_NO_EMPTY);
            if (array_diff($existingGrvs, $grvs) !== []) {
                $this->block($receipt, 'The tracker row contains a GRV unknown to this CMS SKU and order.');

                return;
            }
            if ($current !== $values) {
                $updates = [];
                foreach ($values as $columns => $cells) {
                    if ($current[$columns] === $cells) {
                        continue;
                    }
                    [$start, $end] = explode(':', $columns);
                    $target = $this->sheets->range($tab, "{$start}{$row}:{$end}{$row}");
                    $formulas = $this->sheets->rangeValues($target, $sheet, ['valueRenderOption' => 'FORMULA']);
                    if (collect($formulas[0] ?? [])->contains(fn ($value) => is_string($value) && str_starts_with($value, '='))) {
                        $this->block($receipt, "The tracker row has a formula in {$columns}.");

                        return;
                    }
                    $updates[] = ['range' => $target, 'values' => [$cells]];
                }
                $rechecked = $this->matches($sheet, $tab, $sku, $order);
                if ($rechecked !== $matches || ! $lock->isOwnedByCurrentProcess()) {
                    throw new RuntimeException('The tracker row or synchronization lock changed before writing.');
                }
                $this->sheets->batchUpdateValues($updates, $sheet);
                $verified = $this->matches($sheet, $tab, $sku, $order);
                if (count($verified) !== 1 || reset($verified) !== $values) {
                    throw new RuntimeException('Google Sheets readback did not confirm the receipt values.');
                }
            }

            ProcurementSupplierReceipt::query()->whereIn('id', $receipts->modelKeys())
                ->whereIn('incoming_tracker_status', ['pending', 'retrying', 'failed'])
                ->update(['incoming_tracker_status' => 'synced', 'incoming_tracker_synced_at' => now(), 'incoming_tracker_error' => null]);
        });
    }

    private function matches(string $sheet, string $tab, string $sku, string $order): array
    {
        $matches = [];
        $rows = $this->sheets->rangeValues($this->sheets->range($tab, 'B3:Q'), $sheet, ['valueRenderOption' => 'UNFORMATTED_VALUE']);
        foreach ($rows as $offset => $cells) {
            if (trim((string) ($cells[0] ?? '')) === $sku && trim((string) ($cells[2] ?? '')) === $order) {
                $matches[$offset + 3] = [
                    'H:I' => array_pad(array_slice($cells, 6, 2), 2, ''),
                    'J:N' => array_pad(array_slice($cells, 8, 5), 5, ''),
                    'P:Q' => array_pad(array_slice($cells, 14, 2), 2, ''),
                ];
            }
        }

        return $matches;
    }

    private function block(ProcurementSupplierReceipt $receipt, string $reason): void
    {
        $receipt->update(['incoming_tracker_status' => 'blocked', 'incoming_tracker_error' => $reason]);
        Log::warning('Incoming stock tracker synchronization blocked.', [
            'receipt_id' => $receipt->id, 'grv' => $receipt->grv_number,
            'sku' => $receipt->line?->sku, 'order' => $receipt->line?->order?->order_number,
            'reason' => $reason,
        ]);
    }
}
