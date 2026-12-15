<?php

namespace App\Filament\Resources\ManualStockTransactionResource\Pages;

use App\Filament\Resources\ManualStockTransactionResource;
use App\Filament\Resources\ManualStockTransactionResource\Concerns\InteractsWithManualOrderProducts;
use App\Services\ManualStockTransactionService;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

class EditManualStockTransaction extends EditRecord
{
    use InteractsWithManualOrderProducts;

    protected static string $resource = ManualStockTransactionResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $this->loadOrderLinesFromRecord();
    }

    protected function getHeaderActions(): array
    {
        return [Actions\ViewAction::make(), Actions\DeleteAction::make()];
    }

    protected function getSaveFormAction(): Actions\Action
    {
        return parent::getSaveFormAction()->label('Save order');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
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

    protected function beforeSave(): void
    {
        $this->assertOrderCanBeSubmitted(false);
    }

    protected function afterSave(): void
    {
        $this->persistOrderLines($this->record);
    }
}
