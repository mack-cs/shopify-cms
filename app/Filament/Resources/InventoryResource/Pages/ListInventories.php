<?php

namespace App\Filament\Resources\InventoryResource\Pages;

use App\Filament\Resources\InventoryResource;
use App\Filament\Resources\InventoryAdjustmentRequestResource;
use App\Filament\Resources\InventoryResource\Widgets\InventoryRunBanner;
use App\Jobs\DailyShopifyInventoryRefreshJob;
use App\Jobs\PublishOperationalProcurementRowsJob;
use App\Models\InventoryAdjustmentRequest;
use App\Models\ProcurementIncomingStock;
use App\Models\ProcurementSupplierImportBatch;
use App\Models\ProcurementSupplierOrder;
use App\Models\ProcurementSupplierOrderLine;
use App\Models\ProcurementSupplierReceipt;
use App\Models\Variant;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use App\Models\User;
use App\Enums\PermissionEnum;
use App\Services\AsyncJobStateService;
use App\Services\InventoryAccessService;
use App\Services\Procurement\ProcurementPriceUpdateService;
use App\Services\Procurement\SupplierOrderCsvService;
use App\Services\Procurement\SupplierOrderService;
use App\Services\ProcurementPipelineService;
use App\Services\ProductInventoryCsvImporter;
use Filament\Actions;
use Filament\Actions\StaticAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ListRecords\Tab;
use Filament\Support\Enums\MaxWidth;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ListInventories extends ListRecords
{
    protected static string $resource = InventoryResource::class;

    protected static string $view = 'filament.inventory.list-inventories';

    public ?string $supplierImportBatchUuid = null;

    protected function notifyPreviouslyCapturedOrder(ProcurementSupplierImportBatch $batch): bool
    {
        if ($batch->status !== 'completed') {
            return false;
        }

        $orders = collect($batch->preview_rows)->pluck('order_id')->filter()->unique()->implode(', ');
        Notification::make()
            ->title('Purchase order already captured')
            ->body("The accepted rows were already recorded for order(s): {$orders}. No new rows were created. {$batch->invalid_count} rejected row(s) remain on Rejected Imports.")
            ->warning()
            ->persistent()
            ->send();

        return true;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\ActionGroup::make([
                $this->supplierInputAction('previewSupplierOrdersCsv', 'Upload Supplier Orders', 'order', false, 'info'),
                $this->supplierInputAction('previewSupplierReceiptsCsv', 'Upload Receipts', 'receipt', false, 'info'),
            ])->label('Upload Files')->icon('heroicon-o-arrow-up-tray')->color('info')->button()
                ->visible(fn (): bool => $this->showsSupplierImportActions()),
            $this->supplierInputAction('pasteSupplierOrder', 'Paste Purchase Order', 'order', true, 'warning'),
            $this->supplierInputAction('pasteSupplierReceipts', 'Paste Received Orders', 'receipt', true, 'success'),
            Actions\Action::make('recalculateProcurement')
                ->label('Recalculate Procurement')
                ->icon('heroicon-o-calculator')
                ->color('danger')
                ->visible(fn (): bool => $this->activeTab === 'orders'
                    && app(InventoryAccessService::class)->canUpdateInventory(Auth::user()))
                ->requiresConfirmation()
                ->modalHeading('Run procurement recalculation?')
                ->modalDescription('This queues the full procurement pipeline using the latest CMS supplier orders and inventory. Results and Google Sheets update when the background run completes.')
                ->modalSubmitActionLabel('Queue Recalculation')
                ->action(function (ProcurementPipelineService $pipeline): void {
                    try {
                        $timezone = (string) config('procurement.timezone', 'Africa/Johannesburg');
                        $result = $pipeline->queue(now($timezone)->toDateString(), Auth::id(), forceRecalculation: true);
                        $run = $result['run'];

                        Notification::make()
                            ->title($result['queued'] ? 'Procurement recalculation queued' : 'Procurement recalculation already running')
                            ->body($result['queued']
                                ? "Run #{$run->id} will update predictions and Google Sheets when complete."
                                : "Run #{$run->id} currently has status {$run->status}.")
                            ->success()
                            ->send();
                    } catch (Throwable $e) {
                        Notification::make()->title('Recalculation was not queued')->body($e->getMessage())->danger()->send();
                    }
                }),
            Actions\Action::make('applyPriceUpdates')
                ->label('Apply Price & Cost Updates')
                ->icon('heroicon-o-banknotes')
                ->color('warning')
                ->visible(fn (): bool => $this->activeTab === 'orders'
                    && app(InventoryAccessService::class)->canUpdateInventory(Auth::user()))
                ->requiresConfirmation()
                ->modalHeading('Apply Price & Cost Updates')
                ->modalDescription('Populated New Price and New Cost values are queued for Shopify. Each field is processed independently. SKUs that are not an active catalog variant, have no Shopify ID, or have invalid values are skipped and left in the sheet. Successful fields update Current Price or Current Cost and clear only the confirmed input after Shopify accepts the change.')
                ->modalSubmitActionLabel('Apply Price & Cost Updates')
                ->action(function (ProcurementPriceUpdateService $prices): void {
                    try {
                        $result = $prices->queueFromSheet(Auth::id());
                        $unready = $result['unready_skus'] ?? [];
                        $body = "Queued {$result['queued']} price/cost update row(s). Skipped {$result['skipped_unchanged']} unchanged row(s).";
                        if (($result['skipped_unready'] ?? 0) > 0) {
                            $preview = implode(', ', array_slice($unready, 0, 8));
                            $body .= " Skipped {$result['skipped_unready']} SKU(s) that cannot be sent to Shopify";
                            $body .= $preview !== '' ? ": {$preview}." : '.';
                            $body .= ' Valid fields were still queued. Unready New Price/New Cost cells were left as-is.';
                        }
                        Notification::make()
                            ->title($result['queued'] > 0 ? 'Price and cost updates queued' : 'No price or cost updates to queue')
                            ->body($body)
                            ->success()
                            ->send();
                    } catch (Throwable $e) {
                        Notification::make()->title('Price and cost updates were not queued')->body($e->getMessage())->danger()->persistent()->send();
                    }
                }),
            Actions\Action::make('checkShopifyInventory')
                ->label('Check Shopify Inventory')
                ->icon('heroicon-o-arrow-path')
                ->visible(fn (): bool => $this->activeTab === 'everyday'
                    && app(InventoryAccessService::class)->canAccess(Auth::user()))
                ->requiresConfirmation()
                ->modalHeading('Check Shopify Inventory')
                ->modalDescription('This will read the latest product status and variant inventory from Shopify into the local inventory records without pushing local changes to Shopify.')
                ->modalSubmitActionLabel('Queue Check')
                ->action(function (): void {
                    app(AsyncJobStateService::class)->markQueued(AsyncJobStateService::INVENTORY_CHECK);
                    DailyShopifyInventoryRefreshJob::dispatch(Auth::id());

                    Notification::make()
                        ->title('Shopify inventory check queued')
                        ->body('The read-only Shopify inventory refresh is running in the background.')
                        ->success()
                        ->send();
                }),
            Actions\Action::make('importStockCsv')
                ->label('Import Stock CSV')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('info')
                ->modalWidth(MaxWidth::Medium)
                ->visible(fn (): bool => $this->activeTab === 'everyday'
                    && app(InventoryAccessService::class)->canUpdateInventory(Auth::user()))
                ->modalHeading('Import Stock CSV')
                ->modalDescription('Upload physical On Hand counts, enter one reason for the file, and choose an approver. One request will include every SKU. Stock is sent to Shopify only after approval.')
                ->modalSubmitActionLabel('Request approval')
                ->form([
                    FileUpload::make('file')
                        ->label('CSV File')
                        ->required()
                        ->disk('local')
                        ->directory('imports/inventory')
                        ->storeFileNamesIn('original_filename')
                        ->acceptedFileTypes(['text/csv', 'text/plain', 'application/vnd.ms-excel'])
                        ->helperText('Use SKU and On Hand columns (zero is valid). Product/variant IDs and existing stock column aliases are also supported. Multi-variant products need SKU or variant ID. A Reason column is not required.'),
                    Hidden::make('original_filename'),
                    Textarea::make('reason')->label('Reason for this file')->required()->maxLength(2000)->rows(3)
                        ->helperText('This reason applies to every SKU in the file.'),
                    Select::make('approver_id')->label('Approver')->required()->searchable()
                        ->options(fn (): array => User::query()->where('is_active', true)->permission(PermissionEnum::InventoryUpdate->value)
                            ->whereKeyNot(Auth::id())->orderBy('name')->pluck('name', 'id')->all()),
                ])
                ->action(function (array $data, ProductInventoryCsvImporter $importer): void {
                    $file = is_string($data['file'] ?? null) ? $data['file'] : null;
                    if ($file === null) {
                        Notification::make()
                            ->title('No file selected')
                            ->danger()
                            ->send();

                        return;
                    }

                    try {
                        $request = $importer->createApprovalFromPath(Storage::disk('local')->path($file), (int) Auth::id(),
                            (int) $data['approver_id'], basename((string) ($data['original_filename'] ?? $file)), (string) $data['reason']);
                    } catch (\Illuminate\Validation\ValidationException $e) {
                        $statePath = $this->getMountedActionForm()->getStatePath();
                        $errors = [];
                        foreach ($e->errors() as $field => $messages) {
                            $field = in_array($field, ['file', 'reason', 'approver_id'], true) ? $field : 'file';
                            $errors[$statePath.'.'.$field] = array_merge($errors[$statePath.'.'.$field] ?? [], $messages);
                        }
                        throw \Illuminate\Validation\ValidationException::withMessages($errors);
                    } catch (Throwable $e) {
                        Notification::make()
                            ->title('Stock import failed')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();

                        return;
                    }

                    Notification::make()->title('File approval requested')
                        ->body('Request #'.$request->id.' contains '.$request->items->count().' SKU(s) awaiting the selected approver. Inventory counts have not been changed; the Shopify push will be queued after approval.')
                        ->success()->send();
                }),
            Actions\Action::make('reviewMyInventoryApprovals')
                ->label(fn (): string => 'Review My Approvals'.($this->pendingInventoryApprovalsCount() > 0 ? ' ('.$this->pendingInventoryApprovalsCount().')' : ''))
                ->icon('heroicon-o-clipboard-document-check')
                ->color('warning')
                ->visible(fn (): bool => $this->activeTab === 'inventory_adjustments'
                    && $this->pendingInventoryApprovalsCount() > 0)
                ->url(fn (): string => InventoryAdjustmentRequestResource::getUrl()),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [
            InventoryRunBanner::class,
        ];
    }

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->emptyStateHeading(fn (): string => $this->getTableEmptyStateHeading() ?: 'No variants')
            ->emptyStateDescription(fn (): ?string => $this->getTableEmptyStateDescription());
    }

    protected function applySearchToTableQuery(Builder $query): Builder
    {
        if ($this->activeTab === 'supplier_reports' && filled($this->getTableSearch())) {
            $search = trim((string) $this->getTableSearch());

            return $query->where(function (Builder $query) use ($search): void {
                $query->where('order_number', 'like', '%'.$search.'%')
                    ->orWhereHas('lines', fn (Builder $line): Builder => $line->where('sku', 'like', '%'.$search.'%'));
            });
        }

        return parent::applySearchToTableQuery($query);
    }

    protected function getTableQuery(): ?Builder
    {
        return match ($this->activeTab) {
            'supplier_reports' => ProcurementSupplierOrder::query()
                ->with(['createdBy', 'amendments.amendedBy', 'lines.variant.product', 'lines.draft', 'lines.receipts', 'receipts'])
                ->withCount('lines'),
            'rejected_imports' => ProcurementSupplierImportBatch::query()->where('invalid_count', '>', 0)->latest('id'),
            'grv_reports' => ProcurementSupplierReceipt::query()
                ->with(['line.order', 'line.variant.product', 'createdBy'])
                ->whereNotNull('grv_number')
                ->whereIn('id', ProcurementSupplierReceipt::query()
                    ->selectRaw('MIN(id)')
                    ->whereNotNull('grv_number')
                    ->groupBy('grv_number')),
            default => parent::getTableQuery(),
        };
    }

    private function showsSupplierImportActions(): bool
    {
        return in_array($this->activeTab, ['orders', 'rejected_imports'], true)
            && app(InventoryAccessService::class)->canUpdateInventory(Auth::user());
    }

    private function supplierInputAction(string $name, string $label, string $type, bool $paste, string $color): Actions\Action
    {
        $fields = $paste
            ? [Textarea::make('pasted_rows')->label('Spreadsheet rows')->rows(8)->required()
                ->helperText($type === 'order' ? "Item (optional)\tSKU\tQuantity Ordered\tOrder ID\tETA Date" : "Order ID\tSKU\tQuantity Received")]
            : [FileUpload::make('file')->label('CSV file')->disk('local')->directory('supplier-imports')->acceptedFileTypes(['text/csv', 'text/plain', 'application/vnd.ms-excel'])->required()];

        return Actions\Action::make($name)->label($label)->icon($paste ? 'heroicon-o-clipboard-document-list' : 'heroicon-o-arrow-up-tray')->color($color)
            ->visible(fn (): bool => $this->showsSupplierImportActions())
            ->modalWidth($paste ? MaxWidth::FourExtraLarge : MaxWidth::Medium)
            ->modalSubmitActionLabel('Review rows')
            ->modalDescription('Rows are checked first. Nothing is saved until you confirm the review.')
            ->form($fields)
            ->action(function (array $data, SupplierOrderCsvService $csv, Actions\Action $action) use ($type, $paste): void {
                app(InventoryAccessService::class)->authorizeInventory(Auth::id());
                try {
                    $batch = $paste
                        ? ($type === 'order' ? $csv->previewPastedOrder((string) $data['pasted_rows'], Auth::id()) : $csv->previewPastedReceipt((string) $data['pasted_rows'], Auth::id()))
                        : $csv->preview(Storage::disk('local')->path((string) $data['file']), $type, Auth::id(), basename((string) $data['file']));
                } catch (\Illuminate\Validation\ValidationException $e) {
                    Notification::make()->title('Rows could not be read')->body(collect($e->errors())->flatten()->implode(' '))->warning()->persistent()->send();
                    $action->halt();

                    return;
                }
                if ($batch->status === 'completed') {
                    $this->notifyPreviouslyCapturedOrder($batch);

                    return;
                }
                $this->supplierImportBatchUuid = $batch->uuid;
                $this->replaceMountedAction('reviewSupplierImport');
            });
    }

    public function reviewSupplierImportAction(): Actions\Action
    {
        return Actions\Action::make('reviewSupplierImport')
            ->modalHeading(fn (): string => $this->supplierBatch()?->type === 'receipt' ? 'Review received orders' : 'Review purchase order')
            ->modalDescription('Nothing is saved until you confirm. Cancel closes this review without creating order or receipt rows.')
            ->modalWidth(MaxWidth::FiveExtraLarge)
            ->modalContent(fn () => view('filament.inventory.supplier-import-preview', ['batch' => $this->supplierBatch()]))
            ->modalSubmitAction(function (StaticAction $action): StaticAction {
                $batch = $this->supplierBatch();
                $data = $this->mountedActionsData[array_key_last($this->mountedActionsData ?? [])] ?? [];

                return $action
                    ->label(match (true) {
                        $batch?->type !== 'receipt' => 'Confirm & Save Valid Rows',
                        ($data['receipt_destination'] ?? null) === 'cms' => 'Confirm and Save to CMS',
                        default => 'Confirm and Update Shopify',
                    })
                    ->disabled(! $batch || $batch->valid_count < 1);
            })
            ->modalCancelActionLabel('Cancel')
            ->form(function (SupplierOrderCsvService $csv): array {
                $batch = $this->supplierBatch();
                if (! $batch || $batch->type !== 'receipt' || $batch->valid_count < 1) {
                    return [];
                }
                $warnings = $csv->outOfSequenceWarnings($batch);
                $fields = [];
                if ($warnings->isNotEmpty()) {
                    $fields[] = Textarea::make('out_of_sequence_reason')->label('Reason for receiving a later order')->rows(2)->required()
                        ->helperText($this->outOfSequenceWarningBody($warnings));
                }

                $fields[] = Radio::make('receipt_destination')
                    ->label('How should valid receipts be saved?')
                    ->options([
                        'shopify' => 'Update CMS and Shopify',
                        'cms' => 'Save to CMS only',
                    ])
                    ->descriptions(['cms' => 'Receipts will wait in the CMS until you push them to Shopify.'])
                    ->required()
                    ->in(['shopify', 'cms'])
                    ->validationMessages(['required' => 'Choose how to save the valid receipts.'])
                    ->live();
                $fields[] = Checkbox::make('confirm_shopify_update')
                    ->label('I have reviewed the valid receipts and am ready to update the CMS and Shopify.')
                    ->visible(fn (Get $get): bool => $get('receipt_destination') === 'shopify')
                    ->accepted(fn (Get $get): bool => $get('receipt_destination') === 'shopify')
                    ->validationMessages(['accepted' => 'You must tick this box before updating Shopify.']);

                return $fields;
            })
            ->action(function (array $data, SupplierOrderCsvService $csv, Actions\Action $action): void {
                $batch = $this->supplierBatch();
                if (! $batch) {
                    Notification::make()->title('Rows were not saved')->body('The review expired. Paste or upload the rows again.')->danger()->persistent()->send();
                    $action->halt();

                    return;
                }
                if ($batch->valid_count < 1) {
                    Notification::make()->title('No rows saved')->body('Every row was rejected. Nothing was saved.')->warning()->persistent()->send();
                    $action->halt();

                    return;
                }
                app(InventoryAccessService::class)->authorizeInventory(Auth::id());
                $pushToShopify = $batch->type === 'receipt' && ($data['receipt_destination'] ?? null) === 'shopify';
                try {
                    $saved = $csv->confirm($batch->uuid, Auth::id(), dispatchReceipts: $pushToShopify, outOfSequenceReason: trim((string) ($data['out_of_sequence_reason'] ?? '')), acceptValidRows: true);
                } catch (\Illuminate\Validation\ValidationException $e) {
                    $message = collect($e->errors())->flatten()->implode(' ');
                    if ($pushToShopify && $batch->fresh()?->status === 'completed') {
                        $this->notifyReceiptQueueFailure($message);

                        return;
                    }
                    Notification::make()->title('Rows were not saved')->body($message)->danger()->persistent()->send();
                    $action->halt();

                    return;
                } catch (Throwable $e) {
                    if ($pushToShopify && $batch->fresh()?->status === 'completed') {
                        $this->notifyReceiptQueueFailure($e->getMessage());

                        return;
                    }
                    Notification::make()->title('Rows were not saved')->body($e->getMessage())->danger()->persistent()->send();
                    $action->halt();

                    return;
                }
                if ($saved->status !== 'completed') {
                    Notification::make()->title('Rows were not saved')->body('The import did not finish. Review the rows and try again.')->danger()->persistent()->send();
                    $action->halt();

                    return;
                }
                $this->notifyImportResult($saved, $pushToShopify);
            });
    }

    private function supplierBatch(): ?ProcurementSupplierImportBatch
    {
        if ($this->supplierImportBatchUuid === null) {
            return null;
        }

        return ProcurementSupplierImportBatch::query()->where('uuid', $this->supplierImportBatchUuid)->first();
    }

    private function notifyReceiptQueueFailure(string $message): void
    {
        Notification::make()->title('Receipts saved. Shopify queue needs review.')
            ->body("Check receipt status in Supplier Orders before retrying. {$message}")
            ->warning()->persistent()->send();
    }

    private function notifyImportResult(ProcurementSupplierImportBatch $batch, bool $pushToShopify): void
    {
        $rejected = collect($batch->preview_rows)->filter(fn (array $row): bool => ! ($row['_valid'] ?? false));
        $accepted = collect($batch->preview_rows)->filter(fn (array $row): bool => (bool) ($row['_saved'] ?? false))->count();
        $lines = $rejected->map(function (array $row) use ($batch): string {
            $reason = implode(' ', array_unique((array) ($row['_errors'] ?? data_get($batch->errors, (string) ($row['_row'] ?? ''), []))));

            return 'Row '.($row['_source_row'] ?? $row['_row']).': '.trim((string) (($row['sku'] ?? '').' '.($row['order_id'] ?? ''))).' — '.$reason;
        })->implode("\n");
        $body = "Accepted {$accepted}. Rejected {$rejected->count()}.";
        if ($lines !== '') {
            $body .= "\n".$lines."\nDownload the rejected rows from Rejected Imports.";
        }
        if ($batch->type === 'receipt' && $accepted > 0) {
            $body .= $pushToShopify
                ? "\nValid receipts were saved in the CMS and queued for Shopify."
                : "\nStaged receipts are waiting to be pushed. Shopify is unchanged until you use Push Received To Shopify.";
        }
        $notification = Notification::make()
            ->title(match (true) {
                $accepted < 1 => 'No rows saved',
                $batch->type === 'order' => 'Purchase order created',
                $pushToShopify => 'Received inventory queued',
                default => 'Received quantities staged',
            })
            ->body($body)
            ->persistent();
        $accepted > 0 && $rejected->isEmpty() ? $notification->success() : $notification->warning();
        $notification->send();
    }
    private function outOfSequenceWarningBody(\Illuminate\Support\Collection $warnings): string
    {
        $lines = $warnings->take(10)->map(function (array $warning): string {
            $earlierEta = filled($warning['earlier_eta'] ?? null)
                ? date('d F Y', strtotime((string) $warning['earlier_eta']))
                : 'an earlier date';
            $receivingEta = filled($warning['receiving_eta'] ?? null)
                ? date('d F Y', strtotime((string) $warning['receiving_eta']))
                : 'no ETA';

            return "SKU {$warning['sku']}: earlier order {$warning['earlier_order_number']} has ETA {$earlierEta}; receiving {$warning['receiving_order_number']} with ETA {$receivingEta}.";
        })->implode("\n");

        return "There are earlier pending supplier orders for one or more SKUs. Confirm that the receipt is correct and provide a reason before continuing.\n{$lines}";
    }

    public function skuOnlySupplierOrdersView(): ?View
    {
        if ($this->activeTab !== 'orders') {
            return null;
        }

        $lines = $this->skuOnlySupplierOrderLines($this->getTableSearch());
        if ($lines->isEmpty()) {
            return null;
        }

        return view('filament.inventory.sku-only-supplier-orders', ['lines' => $lines]);
    }

    public function viewSkuOnlySupplierOrderAction(): Actions\Action
    {
        return Actions\Action::make('viewSkuOnlySupplierOrder')
            ->modalHeading(function (array $arguments): string {
                $order = ProcurementSupplierOrder::query()->find($arguments['order'] ?? null);

                return 'Supplier order - '.($order?->order_number ?: 'Order');
            })
            ->modalContent(function (array $arguments) {
                $order = ProcurementSupplierOrder::query()
                    ->with(['createdBy', 'amendments.amendedBy', 'lines.variant.product', 'lines.draft', 'lines.receipts'])
                    ->findOrFail($arguments['order'] ?? 0);

                return view('filament.inventory.supplier-order-report', ['order' => $order]);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalWidth(MaxWidth::FiveExtraLarge);
    }

    public function amendSkuOnlySupplierOrderAction(): Actions\Action
    {
        return Actions\Action::make('amendSkuOnlySupplierOrder')
            ->visible(fn (): bool => app(InventoryAccessService::class)->canUpdateInventory(Auth::user()))
            ->modalHeading('Amend SKU-only supplier order')
            ->form([
                \Filament\Forms\Components\TextInput::make('quantity_ordered')->label('Quantity Ordered')->integer()->minValue(1)->required(),
                \Filament\Forms\Components\DatePicker::make('eta_date')->label('ETA')->native(false),
                Textarea::make('reason')->label('Reason')->rows(3),
            ])
            ->fillForm(function (array $arguments): array {
                $line = $this->skuOnlySupplierOrderLine((int) ($arguments['line'] ?? 0));

                return [
                    'quantity_ordered' => $line->quantity_ordered,
                    'eta_date' => $line->eta_date?->toDateString(),
                ];
            })
            ->action(function (array $arguments, array $data): void {
                $line = $this->skuOnlySupplierOrderLine((int) ($arguments['line'] ?? 0));
                app(SupplierOrderService::class)->amendLine($line, $data, Auth::id(), $data['reason'] ?? null);
                $this->publishSkuOnlyDraftOrder($line);
                Notification::make()->title('Order line amended')->success()->send();
            });
    }

    public function cancelSkuOnlySupplierOrderAction(): Actions\Action
    {
        return Actions\Action::make('cancelSkuOnlySupplierOrder')
            ->visible(fn (): bool => app(InventoryAccessService::class)->canUpdateInventory(Auth::user()))
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Cancel SKU-only supplier order')
            ->form([
                Textarea::make('reason')->label('Reason')->rows(3)->required(),
            ])
            ->action(function (array $arguments, array $data): void {
                $line = $this->skuOnlySupplierOrderLine((int) ($arguments['line'] ?? 0));
                app(SupplierOrderService::class)->cancelOutstanding($line, Auth::id(), $data['reason'] ?? null);
                $this->publishSkuOnlyDraftOrder($line);
                Notification::make()->title('Order line cancelled')->success()->send();
            });
    }

    protected function getTableEmptyStateHeading(): ?string
    {
        if ($this->activeTab === 'orders' && $this->skuOnlySupplierOrderLines($this->getTableSearch())->isNotEmpty()) {
            return 'No matching Shopify variants';
        }

        return null;
    }

    protected function getTableEmptyStateDescription(): ?string
    {
        if ($this->activeTab === 'orders' && $this->skuOnlySupplierOrderLines($this->getTableSearch())->isNotEmpty()) {
            return 'SKU-only supplier orders for this search are listed above.';
        }

        return null;
    }

    private function skuOnlySupplierOrderLine(int $lineId): ProcurementSupplierOrderLine
    {
        return ProcurementSupplierOrderLine::query()
            ->whereKey($lineId)
            ->whereNull('variant_id')
            ->whereNotNull('new_product_draft_id')
            ->firstOrFail();
    }

    private function publishSkuOnlyDraftOrder(ProcurementSupplierOrderLine $line): void
    {
        if (! $line->new_product_draft_id) {
            return;
        }

        try {
            PublishOperationalProcurementRowsJob::dispatch([], draftIds: [(int) $line->new_product_draft_id], appendMissing: true)
                ->onQueue((string) config('procurement.queue', 'procurement'));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** @return Collection<int, ProcurementSupplierOrderLine> */
    private function skuOnlySupplierOrderLines(?string $search = null): Collection
    {
        $search = strtoupper(trim((string) $search));

        return ProcurementSupplierOrderLine::query()
            ->with(['order', 'draft'])
            ->whereNull('variant_id')
            ->whereNotNull('new_product_draft_id')
            ->where('status', 'open')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->whereRaw('UPPER(TRIM(sku)) like ?', ['%'.$search.'%'])
                        ->orWhereHas('order', fn (Builder $order): Builder => $order->whereRaw('UPPER(TRIM(order_number)) like ?', ['%'.$search.'%']));
                });
            })
            ->orderBy('sku')
            ->orderBy('eta_date')
            ->get();
    }

    private function pendingInventoryApprovalsCount(): int
    {
        $userId = Auth::id();

        if ($userId === null) {
            return 0;
        }

        return InventoryAdjustmentRequest::query()
            ->where('status', InventoryAdjustmentRequest::STATUS_PENDING_APPROVAL)
            ->where('approver_id', $userId)
            ->count();
    }

    public function getTabs(): array
    {
        return [
            'everyday' => Tab::make('Everyday Inventory')
                ->icon('heroicon-o-archive-box')
                ->badge((string) Variant::query()->inventoryWorkspaceEligible()->count()),
            'orders' => Tab::make('Supplier Orders')
                ->icon('heroicon-o-truck')
                ->modifyQueryUsing(fn ($query) => $query
                    ->whereHas('product', fn ($product) => $product->nonBundle()))
                ->badge((string) (
                    Variant::query()
                        ->inventoryWorkspaceEligible()
                        ->whereHas('product', fn ($product) => $product->nonBundle())
                        ->whereHas('procurementIncomingStock', fn ($query) => $query
                            ->where('total_quantity_on_order', '>', 0))
                        ->count()
                    + $this->skuOnlySupplierOrderLines()->count()
                ))
                ->badgeColor('info'),
            'supplier_reports' => Tab::make('Supplier Reporting')
                ->icon('heroicon-o-document-chart-bar')
                ->badge((string) ProcurementSupplierOrder::query()->count())
                ->badgeColor('gray'),
            'rejected_imports' => Tab::make('Rejected Imports')
                ->icon('heroicon-o-exclamation-triangle')
                ->badge((string) ProcurementSupplierImportBatch::query()->where('invalid_count', '>', 0)->count())
                ->badgeColor('warning'),
            'grv_reports' => Tab::make('GRV Receipts')
                ->icon('heroicon-o-receipt-percent')
                ->badge((string) ProcurementSupplierReceipt::query()
                    ->whereNotNull('grv_number')
                    ->distinct('grv_number')
                    ->count('grv_number'))
                ->badgeColor('success'),
            'inventory_adjustments' => Tab::make('Inventory Adjustments')
                ->icon('heroicon-o-clipboard-document-check')
                ->modifyQueryUsing(fn ($query) => $query->whereHas('inventoryAdjustmentRequestItems'))
                ->badge((string) Variant::query()
                    ->inventoryWorkspaceEligible()
                    ->whereHas('inventoryAdjustmentRequestItems')
                    ->count())
                ->badgeColor('warning'),
        ];
    }
}
