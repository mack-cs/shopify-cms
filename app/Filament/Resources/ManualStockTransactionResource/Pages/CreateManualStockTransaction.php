<?php

namespace App\Filament\Resources\ManualStockTransactionResource\Pages;

use App\Filament\Resources\ManualStockTransactionResource;
use App\Filament\Resources\ManualStockTransactionResource\Concerns\InteractsWithManualOrderProducts;
use App\Models\ManualStockTransaction;
use App\Services\ManualStockTransactionService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;
use Throwable;

class CreateManualStockTransaction extends CreateRecord
{
    use InteractsWithManualOrderProducts;

    protected static string $resource = ManualStockTransactionResource::class;

    protected bool $haltedForDeductionFailure = false;

    public function mount(): void
    {
        parent::mount();
        $this->orderLines = [];
        $this->forgetOrderAuthorisation();
        $this->data['processing_mode'] = null;
    }

    public function create(bool $another = false): void
    {
        $this->haltedForDeductionFailure = false;
        parent::create($another);
        if ($another && ! $this->haltedForDeductionFailure) {
            $this->resetProcessingSelection();
        }
    }

    public function resetProcessingSelection(): void
    {
        $this->forgetOrderAuthorisation();
        $this->data['processing_mode'] = null;
        $this->form->fill($this->data);
        $this->data['processing_mode'] = null;
        $this->forgetOrderAuthorisation();
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label(fn (): string => $this->orderSubmitLabel());
    }

    protected function getCreateAnotherFormAction(): Action
    {
        return parent::getCreateAnotherFormAction()->label(fn (): string => $this->orderCreateAnotherLabel());
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        try {
            $data['processing_mode'] = app(ManualStockTransactionService::class)->assertProcessingMode($data['processing_mode'] ?? null);
        } catch (ValidationException) {
            throw ValidationException::withMessages([
                'data.processing_mode' => 'Please select an order processing option.',
            ]);
        }

        return $data;
    }

    protected function beforeCreate(): void
    {
        $this->assertOrderCanBeSubmitted(true);
    }

    protected function afterCreate(): void
    {
        $service = app(ManualStockTransactionService::class);
        try {
            $this->persistOrderLines($this->record);
            $record = $this->record->fresh();
            if ($record->processing_mode === ManualStockTransaction::MODE_DEFERRED) {
                return;
            }
            if ($record->processing_mode === ManualStockTransaction::MODE_HISTORICAL) {
                $processed = $service->process($record, auth()->id());
                if ($processed->status !== 'completed') {
                    $this->failDeduction($processed, $processed->last_error ?: 'The historical order was not completed.');
                }
            } else {
                $service->queueOutstanding($record, (int) auth()->id(), $this->overrideConfirmed, $this->confirmedFingerprint);
            }
        } catch (Halt $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $message = $exception instanceof ValidationException
                ? (string) (collect($exception->errors())->flatten()->first() ?: $exception->getMessage())
                : $exception->getMessage();
            $this->failDeduction($this->record->fresh(), $message);
        }
    }

    protected function getCreatedNotification(): ?Notification
    {
        $record = $this->record?->fresh();
        if ($record && in_array($record->status, ['queued', 'processing'], true)) {
            return Notification::make()->success()->title('Order created')->body('Your order has been created successfully. Shopify inventory deductions are being processed in the background. You can safely leave this page. A confirmation email will be sent once processing is complete.');
        }
        if (! $record || $record->status !== 'completed' && $record->processing_mode !== ManualStockTransaction::MODE_DEFERRED) {
            return Notification::make()->danger()->persistent()
                ->title('Shopify inventory was not fully deducted')
                ->body($record?->last_error ?: 'The order was saved, but Shopify inventory was not fully deducted.');
        }
        if ($record->isDeferred() && $record->inventory_update_status !== 'pending') {
            return Notification::make()->danger()->persistent()
                ->title('Shopify inventory was not fully deducted')
                ->body('The order was saved, but it is not marked as a pending Shopify deduction.');
        }

        $title = match ($record->processing_mode) {
            ManualStockTransaction::MODE_PROCESS => 'Order created and Shopify inventory deducted',
            ManualStockTransaction::MODE_DEFERRED => 'Order created. Shopify inventory deduction is pending.',
            ManualStockTransaction::MODE_HISTORICAL => 'Historical order created. Shopify inventory was not changed.',
            default => 'Order created',
        };

        return Notification::make()->success()->title($title);
    }

    private function failDeduction(ManualStockTransaction $record, string $message): never
    {
        $this->haltedForDeductionFailure = true;
        Notification::make()
            ->title('Shopify inventory was not fully deducted')
            ->body($message !== '' ? $message : 'The order was saved, but Shopify inventory was not fully deducted.')
            ->danger()
            ->persistent()
            ->send();
        $this->redirect(static::getResource()::getUrl('view', ['record' => $record]));

        throw new Halt;
    }
}
