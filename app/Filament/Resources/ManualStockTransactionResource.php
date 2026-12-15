<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ManualStockTransactionResource\Pages;
use App\Models\ManualStockTransaction;
use App\Services\InventoryAccessService;
use App\Services\ManualStockTransactionService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class ManualStockTransactionResource extends Resource
{
    public static function canViewAny(): bool
    {
        return app(InventoryAccessService::class)->canUpdateInventory(Auth::user());
    }

    public static function canCreate(): bool
    {
        return static::canViewAny();
    }

    public static function canEdit($record): bool
    {
        return static::canViewAny();
    }

    public static function canView($record): bool
    {
        return static::canViewAny();
    }

    protected static ?string $model = ManualStockTransaction::class;

    protected static ?string $navigationGroup = 'Inventory';

    protected static ?string $navigationLabel = 'Manual / Direct Orders';

    protected static ?string $navigationIcon = 'heroicon-o-arrow-right-end-on-rectangle';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Transaction details')->schema([
                Forms\Components\Select::make('transaction_type')->options(ManualStockTransaction::TYPES)->required()->default('direct_order'),
                Forms\Components\TextInput::make('recipient_name')->label('Customer / recipient')->required()->maxLength(255),
                Forms\Components\TextInput::make('reference_number')->label('Invoice / reference')->maxLength(255),
                Forms\Components\DatePicker::make('transaction_date')->required()->default(now()),
                Forms\Components\Textarea::make('notes')->columnSpanFull(),
            ])->columns(2),
            Forms\Components\Section::make('Products')->headerActions([
                Forms\Components\Actions\Action::make('downloadOrderTemplate')->label('Download template')->icon('heroicon-o-arrow-down-tray')->color('gray')->outlined()
                    ->url(fn (): string => route('filament.admin.manual-orders.product-template')),
            ])->schema([
                Forms\Components\Placeholder::make('order_products')->hiddenLabel()->dehydrated(false)->columnSpanFull()
                    ->content(fn ($livewire) => view('filament.forms.manual-order-products', ['orderPage' => $livewire])),
            ]),
            Forms\Components\Section::make(new HtmlString('Order processing <sup class="text-danger-600 dark:text-danger-400 font-medium">*</sup>'))->schema([
                Forms\Components\Radio::make('processing_mode')
                    ->hiddenLabel()
                    ->options(ManualStockTransaction::PROCESSING_OPTIONS)
                    ->required()
                    ->default(null)
                    ->live()
                    ->rules([Rule::in(array_keys(ManualStockTransaction::PROCESSING_OPTIONS))])
                    ->validationMessages([
                        'required' => 'Please select an order processing option.',
                        'in' => 'Please select an order processing option.',
                    ])
                    ->disabled(fn (string $operation): bool => $operation === 'edit')
                    ->dehydrated()
                    ->afterStateUpdated(function ($state, $old, $livewire): void {
                        if ($state === $old || ! method_exists($livewire, 'forgetOrderAuthorisation')) {
                            return;
                        }
                        $livewire->forgetOrderAuthorisation();
                        $livewire->refreshOrderInventory();
                    }),
                Forms\Components\Placeholder::make('order_confirmation')
                    ->hiddenLabel()
                    ->dehydrated(false)
                    ->visible(fn (string $operation): bool => $operation === 'create')
                    ->content(fn ($livewire) => view('filament.forms.manual-order-confirmation', ['orderPage' => $livewire])),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn ($query) => $query->orderByDesc('transaction_date')->orderByDesc('created_at'))->columns([
            Tables\Columns\TextColumn::make('transaction_date')->date()->sortable(),
            Tables\Columns\TextColumn::make('reference_number')->searchable()->sortable()->placeholder('—'),
            Tables\Columns\TextColumn::make('recipient_name')->searchable()->sortable(),
            Tables\Columns\TextColumn::make('transaction_type')->formatStateUsing(fn ($state) => ManualStockTransaction::TYPES[$state] ?? $state)->badge()->sortable(),
            Tables\Columns\TextColumn::make('items.product_title')->label('Products')->listWithLineBreaks()->searchable(),
            Tables\Columns\TextColumn::make('items.sku')->label('SKUs')->searchable()->listWithLineBreaks()->toggleable(isToggledHiddenByDefault: true),
            Tables\Columns\TextColumn::make('status')->badge()->sortable()
                ->formatStateUsing(fn ($state, ManualStockTransaction $record): string => $record->workflowLabel())
                ->color(fn ($state, ManualStockTransaction $record): string => match ($record->workflowLabel()) {
                    'Successfully completed Shopify deduction' => 'success',
                    'Failed Shopify deduction', 'Partially completed Shopify deduction', 'Shopify on-hand inventory is insufficient' => 'danger',
                    'Pending Shopify deduction', 'Shopify inventory could not be verified', 'Waiting for Shopify API capacity' => 'warning',
                    'Historical transaction' => 'gray',
                    'Queued for Shopify deduction', 'Shopify deduction in progress' => 'info',
                    default => 'gray',
                }),
            Tables\Columns\TextColumn::make('inventory_update_status')->label('Inventory updated')->badge()
                ->formatStateUsing(fn ($state): string => $state === 'pending' ? 'Pending deduction' : (string) $state),
            Tables\Columns\IconColumn::make('is_historical')->label('Historical')->boolean(),
            Tables\Columns\TextColumn::make('creator.name')->label('Created by')->sortable(),
            Tables\Columns\TextColumn::make('created_at')->dateTime()->sortable()->toggleable(),
        ])->filters([
            Tables\Filters\SelectFilter::make('transaction_type')->options(ManualStockTransaction::TYPES),
            Tables\Filters\SelectFilter::make('status')->options(array_combine(['draft', 'ready', 'processing', 'completed', 'needs_attention', 'partially_failed', 'failed'], ['Draft', 'Ready', 'Processing', 'Completed', 'Needs attention', 'Partially failed', 'Failed'])),
            Tables\Filters\SelectFilter::make('processing_mode')->options(ManualStockTransaction::PROCESSING_OPTIONS),
            Tables\Filters\Filter::make('transaction_date')->form([
                Forms\Components\DatePicker::make('from'), Forms\Components\DatePicker::make('until'),
            ])->query(fn ($query, array $data) => $query
                ->when($data['from'] ?? null, fn ($q, $date) => $q->whereDate('transaction_date', '>=', $date))
                ->when($data['until'] ?? null, fn ($q, $date) => $q->whereDate('transaction_date', '<=', $date))),
        ])->actions([
            Tables\Actions\ViewAction::make(), Tables\Actions\EditAction::make()->visible(fn ($record) => in_array($record->status, ['draft', 'ready', 'needs_attention', 'failed'], true)),
            Tables\Actions\Action::make('preview')->label('Preview inventory')->icon('heroicon-o-eye')->color('info')
                ->visible(fn ($record) => in_array($record->status, ['draft', 'ready', 'needs_attention', 'failed'], true))->action(function ($record, ManualStockTransactionService $service): void {
                    try {
                        $service->prepare($record);
                        Notification::make()->title('Inventory impact preview refreshed')->success()->send();
                    } catch (Throwable $e) {
                        Notification::make()->title('Preview failed')->body($e->getMessage())->danger()->persistent()->send();
                    }
                }),
            Tables\Actions\Action::make('process')->label(fn (ManualStockTransaction $record): string => $record->is_historical ? 'Complete historical record' : 'Confirm & deduct in Shopify')
                ->icon('heroicon-o-check-circle')->color('danger')
                ->modalHeading(fn (ManualStockTransaction $record): string => $record->is_historical ? 'Complete historical record' : 'Deduct Shopify inventory')
                ->modalDescription(fn (ManualStockTransaction $record): string => $record->is_historical
                    ? 'This records the transaction only. Shopify inventory will not change, and the order is not left pending deduction.'
                    : 'This deducts the outstanding quantity from Shopify. Completed rows are not deducted again. Insufficient stock needs a new confirmation and is not taken from an earlier order.')
                ->modalSubmitActionLabel(fn (ManualStockTransaction $record): string => $record->is_historical ? 'Complete historical record' : 'Deduct Shopify inventory')
                ->form(fn (ManualStockTransaction $record): array => static::shopifyDeductionForm($record))
                ->visible(fn (ManualStockTransaction $record): bool => static::canDeduct($record))
                ->action(function (ManualStockTransaction $record, array $data): void {
                    static::runShopifyDeduction($record, $data);
                }),
        ])->recordUrl(fn ($record) => self::getUrl('view', ['record' => $record]));
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            ViewEntry::make('deduction_progress')->hiddenLabel()->columnSpanFull()
                ->visible(fn (ManualStockTransaction $record): bool => ! $record->is_historical && $record->processing_mode !== ManualStockTransaction::MODE_HISTORICAL)
                ->view('filament.infolists.manual-stock-progress'),
            Section::make('Transaction')->schema([
                TextEntry::make('transaction_type')->formatStateUsing(fn ($state) => ManualStockTransaction::TYPES[$state] ?? $state),
                TextEntry::make('recipient_name'), TextEntry::make('reference_number'), TextEntry::make('transaction_date')->date(),
                TextEntry::make('status')->badge()
                    ->formatStateUsing(fn ($state, ManualStockTransaction $record): string => $record->workflowLabel())
                    ->color(fn (ManualStockTransaction $record): string => match ($record->workflowLabel()) {
                        'Successfully completed Shopify deduction' => 'success',
                        'Failed Shopify deduction', 'Partially completed Shopify deduction', 'Shopify on-hand inventory is insufficient' => 'danger',
                        'Pending Shopify deduction', 'Shopify inventory could not be verified', 'Waiting for Shopify API capacity' => 'warning',
                        'Historical transaction' => 'gray',
                        'Queued for Shopify deduction', 'Shopify deduction in progress' => 'info',
                        default => 'gray',
                    }),
                TextEntry::make('inventory_update_status')->badge()
                    ->formatStateUsing(fn ($state): string => $state === 'pending' ? 'Pending deduction' : (string) $state),
                TextEntry::make('inventory_override_authorised')->label('Insufficient-stock override')->badge()
                    ->formatStateUsing(fn ($state): string => $state ? 'Authorised' : 'No')
                    ->color(fn ($state): string => $state ? 'warning' : 'gray'),
                TextEntry::make('overrideAuthoriser.name')->label('Override authorised by')->placeholder('—'),
                TextEntry::make('inventory_override_authorised_at')->label('Override authorised at')->dateTime()->placeholder('—'),
                TextEntry::make('is_historical')->label('Historical / backfill')->formatStateUsing(fn ($state): string => $state ? 'Yes' : 'No')->badge()->color(fn ($state): string => $state ? 'warning' : 'gray'),
                TextEntry::make('creator.name'), TextEntry::make('processor.name'), TextEntry::make('created_at')->dateTime(), TextEntry::make('processed_at')->dateTime(),
                TextEntry::make('notes')->columnSpanFull(), TextEntry::make('last_error')->color('danger')->columnSpanFull(),
            ])->columns(4),
            RepeatableEntry::make('items')->label('Ordered products')->schema([TextEntry::make('product_title'), TextEntry::make('sku'), TextEntry::make('quantity'),
                TextEntry::make('is_stack')->label('Stack product')->formatStateUsing(fn ($state): string => $state ? 'Yes' : 'No')->badge()->color(fn ($state): string => $state ? 'info' : 'gray'),
                TextEntry::make('processing_result')->columnSpanFull()])->columns(4),
            RepeatableEntry::make('impacts')->label('Shopify inventory impact / component movement ledger')->schema([
                TextEntry::make('product_title'), TextEntry::make('sku'), TextEntry::make('quantity_required')->label('Deduct'),
                TextEntry::make('available_before'), TextEntry::make('on_hand_before'),
                TextEntry::make('expected_available_after')->placeholder('—'), TextEntry::make('expected_on_hand_after')->placeholder('—'),
                TextEntry::make('available_after'), TextEntry::make('on_hand_after'),
                TextEntry::make('override_authorised')->label('Override')->badge()
                    ->formatStateUsing(fn ($state): string => $state ? 'Authorised' : 'No')
                    ->color(fn ($state): string => $state ? 'warning' : 'gray'),
                TextEntry::make('status')->badge(), TextEntry::make('error_message')->color('danger')->columnSpanFull(),
                TextEntry::make('sources_summary')->label('Ordered product source(s)')
                    ->state(fn ($record): string => collect($record->sources ?? [])->map(
                        fn ($source): string => ($source['product'] ?? 'Product').' x '.($source['ordered_quantity'] ?? '?')
                            .' -> component '.($source['component_quantity_total'] ?? '?')
                    )->implode("\n"))
                    ->columnSpanFull(),
            ])->columns(4),
        ]);
    }

    public static function canDelete($record): bool
    {
        return static::canViewAny() && $record->status === 'draft';
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListManualStockTransactions::route('/'), 'create' => Pages\CreateManualStockTransaction::route('/create'), 'edit' => Pages\EditManualStockTransaction::route('/{record}/edit'), 'view' => Pages\ViewManualStockTransaction::route('/{record}')];
    }

    public static function canDeduct(ManualStockTransaction $record): bool
    {
        return static::canViewAny()
            && $record->status !== 'completed'
            && in_array($record->status, ['ready', 'failed', 'partially_failed', 'needs_attention', 'queued'], true);
    }

    /**
     * @return array<int, Forms\Components\Component>
     */
    public static function shopifyDeductionForm(ManualStockTransaction $record): array
    {
        if ($record->is_historical || $record->processing_mode === ManualStockTransaction::MODE_HISTORICAL) {
            return [];
        }
        try {
            $preview = app(ManualStockTransactionService::class)->previewOutstanding($record);
        } catch (Throwable $exception) {
            return [
                Forms\Components\Placeholder::make('deduction_error')->label('Shopify inventory')->content($exception->getMessage()),
                Forms\Components\Hidden::make('deduction_blocked')->default('1'),
            ];
        }
        if ($preview['short'] === []) {
            return [
                Forms\Components\Placeholder::make('deduction_ready')->label('Shopify inventory')
                    ->content('The outstanding quantity will be deducted. Rows that already succeeded are left unchanged.'),
            ];
        }

        $items = collect($preview['short'])->map(function (array $row): string {
            return '<li><strong>'.e((string) $row['sku']).'</strong>'
                .' — on hand '.(int) ($row['on_hand'] ?? 0)
                .', requested deduction '.(int) $row['quantity']
                .', shortfall '.(int) ($row['shortfall'] ?? max(0, (int) $row['quantity'] - (int) ($row['on_hand'] ?? 0)))
                .'</li>';
        })->implode('');

        return [
            Forms\Components\Placeholder::make('shortages')->label('Insufficient on-hand inventory')
                ->content(new HtmlString('<p>'.e(ManualStockTransaction::ON_HAND_BLOCKED).'</p><ul>'.$items.'</ul>')),
            Forms\Components\Hidden::make('on_hand_blocked')->default('1'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function runShopifyDeduction(ManualStockTransaction $record, array $data): void
    {
        if ($record->is_historical || $record->processing_mode === ManualStockTransaction::MODE_HISTORICAL) {
            $processed = app(ManualStockTransactionService::class)->process($record, Auth::id());
            if ($processed->status !== 'completed') {
                Notification::make()->title('The historical order was not completed')->body((string) $processed->last_error)->danger()->persistent()->send();

                return;
            }
            Notification::make()->title('Historical order completed. Shopify inventory was not changed.')->success()->send();

            return;
        }
        if (($data['deduction_blocked'] ?? null) === '1') {
            Notification::make()->title('Shopify inventory was not deducted')->body('Shopify inventory could not be verified. Nothing was deducted.')->danger()->persistent()->send();

            return;
        }
        if (($data['on_hand_blocked'] ?? null) === '1') {
            Notification::make()->title('Shopify inventory was not deducted')->body(ManualStockTransaction::ON_HAND_BLOCKED)->danger()->persistent()->send();

            return;
        }

        try {
            app(InventoryAccessService::class)->authorizeInventory(Auth::id());
            $processed = app(ManualStockTransactionService::class)->queueOutstanding(
                $record->fresh(),
                (int) Auth::id(),
                (bool) ($data['inventory_override'] ?? false),
                is_string($data['override_fingerprint'] ?? null) ? $data['override_fingerprint'] : null,
            );
        } catch (ValidationException $exception) {
            $message = (string) (collect($exception->errors())->flatten()->first() ?: $exception->getMessage());
            Notification::make()->title('Shopify inventory was not deducted')->body($message)->danger()->persistent()->send();

            throw $exception;
        } catch (Throwable $exception) {
            Notification::make()->title('Shopify inventory was not fully deducted')->body($exception->getMessage())->danger()->persistent()->send();

            return;
        }

        $processed->refresh();
        if (in_array($processed->status, ['queued', 'processing'], true)) {
            Notification::make()->title('Shopify inventory deductions are being processed in the background. You can leave this page.')->success()->send();

            return;
        }
        if ($processed->status !== 'completed') {
            Notification::make()
                ->title('Shopify inventory was not fully deducted')
                ->body($processed->last_error ?: 'Retry deducts the outstanding rows only. Successful rows are not deducted again.')
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        Notification::make()->title('Shopify inventory deducted')->success()->send();
    }
}
