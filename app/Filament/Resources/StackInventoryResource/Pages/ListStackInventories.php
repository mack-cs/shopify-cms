<?php

namespace App\Filament\Resources\StackInventoryResource\Pages;

use App\Filament\Resources\StackInventoryResource;
use App\Jobs\CheckShopifyStackInventory;
use App\Services\StackInventoryAuditService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ListRecords\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use League\Csv\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ListStackInventories extends ListRecords
{
    protected static string $resource = StackInventoryResource::class;

    public function getTabs(): array
    {
        $shopifyStatuses = collect(StackInventoryResource::shopifyReport()['rows'] ?? [])
            ->map(fn (array $row): string => strtolower((string) ($row['parent']['product_status'] ?? $row['last_product_status'] ?? '')))
            ->filter();

        $tabs = [];
        foreach (['active' => 'Active', 'draft' => 'Drafts', 'archived' => 'Archived'] as $status => $label) {
            $observedIds = $shopifyStatuses->filter(fn (string $value): bool => $value === $status)->keys()->all();
            $tabs[$status] = Tab::make($label)->modifyQueryUsing(
                fn (Builder $query): Builder => $query->where(fn (Builder $query): Builder => $query
                    ->whereKey($observedIds)
                    ->orWhere(fn (Builder $fallback): Builder => $fallback
                        ->whereKeyNot($shopifyStatuses->keys()->all())
                        ->whereRaw('LOWER(status) = ?', [$status]))),
            );
        }

        return $tabs;
    }

    public function mount(): void
    {
        parent::mount();

        $checkedAt = StackInventoryResource::shopifyReport()['checked_at'] ?? null;
        if (($checkedAt === null || \Illuminate\Support\Carbon::parse($checkedAt)->lt(now()->subMinutes(CheckShopifyStackInventory::FRESH_MINUTES)))
            && !Cache::has(CheckShopifyStackInventory::ERROR_KEY)) {
            try {
                $this->queueShopifyCheck();
            } catch (\Throwable $exception) {
                report($exception);
                Cache::put(CheckShopifyStackInventory::ERROR_KEY, true, now()->addMinutes(2));
            }
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('checkShopifyStock')
                ->label('Check Shopify Stock')
                ->icon('heroicon-o-arrow-path')
                ->disabled(fn (): bool => Cache::has(CheckShopifyStackInventory::PENDING_KEY))
                ->action(function (): void {
                    $this->authorizeAccess();
                    if ($this->queueShopifyCheck()) {
                        Notification::make()->title('Shopify stock check queued')->success()->send();
                    }
                }),
            Action::make('exportCsv')
                ->label('Export CSV')
                ->icon('heroicon-o-arrow-down-tray')
                ->action(fn (): StreamedResponse => $this->exportCsv()),
        ];
    }

    private function queueShopifyCheck(): bool
    {
        $this->authorizeAccess();
        if (!Cache::add(CheckShopifyStackInventory::PENDING_KEY, true, now()->addHour())) {
            return false;
        }

        Cache::forget(CheckShopifyStackInventory::ERROR_KEY);
        try {
            CheckShopifyStackInventory::dispatch();
        } catch (\Throwable $exception) {
            Cache::forget(CheckShopifyStackInventory::PENDING_KEY);
            throw $exception;
        }

        return true;
    }

    public function exportCsv(): StreamedResponse
    {
        $this->authorizeAccess();
        $query = $this->getFilteredSortedTableQuery();

        return response()->streamDownload(function () use ($query): void {
            $csv = Writer::createFromPath('php://output', 'w');
            $csv->insertOne([
                'Stack Name', 'Stack SKU', 'Stack Status', 'Stack Status Reason',
                'Component', 'Component Name', 'Component SKU', 'Quantity Per Stack',
                'Available', 'On Hand', 'Component Status', 'Component Status Reason', 'Last Synced At',
            ]);

            foreach ($query->lazy(200) as $stack) {
                $audit = new StackInventoryAuditService();
                $health = $audit->health($stack);
                $base = [$stack->title, $stack->sku, $health['status'], $health['reason']];
                $position = 1;
                while (($component = $audit->component($stack, $position)) !== null) {
                    $csv->insertOne(array_merge($base, [
                        $position, $component['title'], $component['sku'], $component['quantity_per_stack'],
                        $component['tracked'] === false ? 'Not tracked' : ($component['available'] ?? 'Unknown'),
                        $component['tracked'] === false ? 'Not tracked' : ($component['on_hand'] ?? 'Unknown'),
                        $component['status'], $component['reason'], $component['synced_at']?->toIso8601String(),
                    ]));
                    $position++;
                }
                if ($position === 1) {
                    $csv->insertOne(array_merge($base, array_fill(0, 9, '')));
                }
            }
        }, 'stack-inventory-'.now()->format('Y-m-d-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function getSubheading(): ?string
    {
        $checkedAt = StackInventoryResource::shopifyReport()['checked_at'] ?? null;
        $result = $checkedAt
            ? 'Latest Shopify check: '.\Illuminate\Support\Carbon::parse($checkedAt)->timezone(config('app.timezone'))->format('d/m/Y H:i').'.'
            : 'Shopify sellability appears after the first check. Component stock columns show the last CMS sync.';

        return match (true) {
            Cache::has(CheckShopifyStackInventory::PENDING_KEY) => 'Checking Shopify in the background. '.$result,
            Cache::has(CheckShopifyStackInventory::ERROR_KEY) => 'The Shopify stock check failed. '.$result,
            default => $result,
        };
    }
}
