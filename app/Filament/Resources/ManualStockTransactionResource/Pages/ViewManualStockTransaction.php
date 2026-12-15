<?php

namespace App\Filament\Resources\ManualStockTransactionResource\Pages;

use App\Filament\Resources\ManualStockTransactionResource;
use App\Models\ManualStockTransaction;
use App\Services\ManualStockTransactionService;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewManualStockTransaction extends ViewRecord
{
    protected static string $resource = ManualStockTransactionResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $this->refreshProcessingStatus();
    }

    public function refreshProcessingStatus(): void
    {
        $record = $this->getRecord();
        if ($record instanceof ManualStockTransaction) {
            app(ManualStockTransactionService::class)->recoverIfStale($record);
            $record->refresh();
            $record->load('impacts');
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make()->visible(fn (): bool => in_array($this->record->status, ['draft', 'ready', 'needs_attention', 'failed'], true)),
            Actions\Action::make('retryInventory')
                ->label(fn (): string => $this->record->is_historical ? 'Complete historical record' : ($this->record->status === 'failed' ? 'Retry failed inventory update' : 'Confirm & deduct in Shopify'))
                ->icon('heroicon-o-arrow-path')
                ->color('danger')
                ->modalHeading(fn (): string => $this->record->is_historical ? 'Complete historical record' : 'Deduct Shopify inventory')
                ->modalDescription(fn (): string => $this->record->is_historical
                    ? 'This records the transaction only. Shopify inventory will not change, and the order is not left pending deduction.'
                    : 'This queues the outstanding Shopify deductions. Completed rows are not deducted again. Insufficient stock needs a new confirmation. You can leave this page while processing continues.')
                ->modalSubmitActionLabel(fn (): string => $this->record->is_historical ? 'Complete historical record' : 'Deduct Shopify inventory')
                ->form(fn (): array => ManualStockTransactionResource::shopifyDeductionForm($this->record))
                ->visible(fn (): bool => $this->record instanceof ManualStockTransaction && ManualStockTransactionResource::canDeduct($this->record))
                ->action(function (array $data): void {
                    ManualStockTransactionResource::runShopifyDeduction($this->record, $data);
                    $this->redirect(static::getResource()::getUrl('view', ['record' => $this->record]));
                }),
        ];
    }
}
