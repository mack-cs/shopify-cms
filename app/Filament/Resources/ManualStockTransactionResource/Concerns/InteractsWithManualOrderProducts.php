<?php

namespace App\Filament\Resources\ManualStockTransactionResource\Concerns;

use App\Models\ManualStockTransaction;
use App\Models\Product;
use App\Services\ManualStock\ManualStockOrderImporter;
use App\Services\ManualStockTransactionService;
use Illuminate\Validation\ValidationException;
use Livewire\WithFileUploads;
use Throwable;

trait InteractsWithManualOrderProducts
{
    use WithFileUploads;

    public array $orderLines = [];

    public array $inventoryPreview = [
        'lines' => [],
        'warnings' => [],
        'unverified' => false,
        'unverified_message' => null,
        'fingerprint' => null,
        'product_count' => 0,
        'unit_count' => 0,
    ];

    public array $importErrors = [];

    public array $pendingImportLines = [];

    public bool $importChoiceRequired = false;

    public bool $overrideConfirmed = false;

    public ?string $confirmedFingerprint = null;

    public string $productSearch = '';

    public $orderFile = null;

    private bool $normalisingOrderLines = false;

    private ?string $orderLineSignatureBeforeUpdate = null;

    public function orderProcessingMode(): ?string
    {
        $mode = $this->data['processing_mode'] ?? null;

        return is_string($mode) && $mode !== '' ? $mode : null;
    }

    public function orderIsHistorical(): bool
    {
        return $this->orderProcessingMode() === ManualStockTransaction::MODE_HISTORICAL;
    }

    public function orderIsImmediate(): bool
    {
        return $this->orderProcessingMode() === ManualStockTransaction::MODE_PROCESS;
    }

    public function orderIsDeferred(): bool
    {
        return $this->orderProcessingMode() === ManualStockTransaction::MODE_DEFERRED;
    }

    public function orderSubmitLabel(): string
    {
        return match ($this->orderProcessingMode()) {
            ManualStockTransaction::MODE_PROCESS => 'Create & deduct inventory',
            ManualStockTransaction::MODE_HISTORICAL => 'Create historical order',
            default => 'Create order',
        };
    }

    public function orderCreateAnotherLabel(): string
    {
        return match ($this->orderProcessingMode()) {
            ManualStockTransaction::MODE_PROCESS => 'Create & deduct inventory & create another',
            ManualStockTransaction::MODE_HISTORICAL => 'Create historical order & create another',
            default => 'Create & create another',
        };
    }

    public function updatingOrderLines(): void
    {
        $this->orderLineSignatureBeforeUpdate ??= $this->orderLineConfirmationSignature();
    }

    public function updatedOrderLines(): void
    {
        if ($this->normalisingOrderLines) {
            return;
        }
        $before = $this->orderLineSignatureBeforeUpdate;
        $this->normalisingOrderLines = true;
        $this->normaliseOrderLines();
        $this->normalisingOrderLines = false;
        $this->orderLineSignatureBeforeUpdate = null;
        if ($before !== null && $before !== $this->orderLineConfirmationSignature()) {
            $this->forgetOrderAuthorisation();
        }
        $this->refreshOrderInventory();
    }

    public function updatedOverrideConfirmed(bool $value): void
    {
        if ($this->normalisingOrderLines) {
            return;
        }
        $this->normalisingOrderLines = true;
        try {
            if (! $value || $this->orderIsHistorical()) {
                $this->confirmedFingerprint = null;
                $this->overrideConfirmed = false;

                return;
            }
            $preview = $this->inventoryPreview;
            if (($preview['warnings'] ?? []) === [] || ($preview['unverified'] ?? false) || empty($preview['fingerprint'])) {
                $this->overrideConfirmed = false;
                $this->confirmedFingerprint = null;

                return;
            }
            $this->confirmedFingerprint = $preview['fingerprint'];
        } finally {
            $this->normalisingOrderLines = false;
        }
    }

    public function updatedOrderFile(): void
    {
        if (! is_object($this->orderFile) || ! method_exists($this->orderFile, 'getRealPath')) {
            return;
        }
        try {
            $result = app(ManualStockOrderImporter::class)->import(
                $this->orderFile->getRealPath(),
                $this->orderFile->getClientOriginalName(),
            );
        } catch (Throwable $exception) {
            $this->importErrors = [['row' => null, 'sku' => null, 'message' => $exception->getMessage()]];
            $this->orderFile = null;

            return;
        }
        $this->orderFile = null;
        if ($result['errors'] !== []) {
            $this->importErrors = $result['errors'];
            $this->pendingImportLines = [];
            $this->importChoiceRequired = false;

            return;
        }
        $this->importErrors = [];
        if ($this->orderLines !== []) {
            $this->pendingImportLines = $result['lines'];
            $this->importChoiceRequired = true;

            return;
        }
        $this->replaceOrderLines($result['lines']);
    }

    public function applyPendingImport(string $mode): void
    {
        if (! in_array($mode, ['append', 'replace'], true) || $this->pendingImportLines === []) {
            return;
        }
        $lines = app(ManualStockOrderImporter::class)->merge($this->orderLines, $this->pendingImportLines, $mode);
        $this->pendingImportLines = [];
        $this->importChoiceRequired = false;
        $this->replaceOrderLines($lines);
    }

    public function cancelPendingImport(): void
    {
        $this->pendingImportLines = [];
        $this->importChoiceRequired = false;
    }

    public function addOrderProduct(int $productId): void
    {
        $product = Product::query()->with('variants')->find($productId);
        if (! $product instanceof Product) {
            return;
        }
        try {
            $resolved = app(ManualStockTransactionService::class)->resolvePurchasedProduct($product);
        } catch (Throwable $exception) {
            $this->importErrors[] = ['row' => null, 'sku' => $product->variants->first()?->sku, 'message' => $exception->getMessage()];

            return;
        }
        $sku = (string) ($resolved['variant']?->sku ?? '');
        foreach ($this->orderLines as $index => $line) {
            if ($sku !== '' && ($line['sku'] ?? '') === $sku) {
                $this->orderLines[$index]['quantity'] = (int) $line['quantity'] + 1;
                $this->orderLines[$index]['last_valid_quantity'] = $this->orderLines[$index]['quantity'];
                $this->productSearch = '';
                $this->forgetOrderAuthorisation();
                $this->refreshOrderInventory();

                return;
            }
        }
        $this->orderLines[] = [
            'product_id' => $product->id,
            'variant_id' => $resolved['variant']?->id,
            'sku' => $sku,
            'product_title' => $product->title,
            'quantity' => 1,
            'last_valid_quantity' => 1,
        ];
        $this->productSearch = '';
        $this->importErrors = [];
        $this->forgetOrderAuthorisation();
        $this->refreshOrderInventory();
    }

    public function removeOrderLine(int $index): void
    {
        unset($this->orderLines[$index]);
        $this->orderLines = array_values($this->orderLines);
        $this->forgetOrderAuthorisation();
        $this->refreshOrderInventory();
    }

    /**
     * @return list<array{id: int, label: string}>
     */
    public function productMatches(): array
    {
        $search = trim($this->productSearch);
        if (mb_strlen($search) < 2) {
            return [];
        }

        return Product::query()->activeStatus()->with('variants')
            ->where(fn ($query) => $query->where('title', 'like', "%{$search}%")->orWhereHas('variants', fn ($variants) => $variants->where('sku', 'like', "%{$search}%")))
            ->orderBy('title')->limit(8)->get()
            ->map(fn (Product $product): array => [
                'id' => $product->id,
                'label' => $product->title.' · '.($product->variants->first()?->sku ?: 'No SKU'),
            ])->all();
    }

    public function refreshOrderInventory(): array
    {
        $preview = app(ManualStockTransactionService::class)->previewLines($this->orderLines, $this->orderIsHistorical());
        $fingerprint = $preview['fingerprint'] ?? null;
        if ($this->overrideConfirmed && $fingerprint !== $this->confirmedFingerprint) {
            $this->overrideConfirmed = false;
            $this->confirmedFingerprint = null;
        }
        $this->inventoryPreview = $preview;

        return $preview;
    }

    public function forgetOrderAuthorisation(): void
    {
        $this->overrideConfirmed = false;
        $this->confirmedFingerprint = null;
    }

    public function assertOrderCanBeSubmitted(bool $creating = false): void
    {
        if ($this->importErrors !== []) {
            throw ValidationException::withMessages(['orderFile' => 'Resolve the import errors before saving this order.']);
        }
        if ($this->importChoiceRequired) {
            throw ValidationException::withMessages(['orderFile' => 'Choose whether to append to or replace the existing products.']);
        }
        if ($this->orderLines === []) {
            throw ValidationException::withMessages(['orderLines' => 'Add at least one product.']);
        }
        foreach ($this->orderLines as $index => $line) {
            if (preg_match('/^[1-9]\d*$/', (string) ($line['quantity'] ?? '')) !== 1) {
                throw ValidationException::withMessages(["orderLines.{$index}.quantity" => 'Quantity must be a positive whole number.']);
            }
        }
        try {
            app(ManualStockTransactionService::class)->assertProcessingMode($this->orderProcessingMode());
        } catch (ValidationException) {
            throw ValidationException::withMessages([
                'data.processing_mode' => 'Please select an order processing option.',
            ]);
        }
        if (! $creating || ! $this->orderIsImmediate()) {
            return;
        }
        $preview = $this->refreshOrderInventory();
        if ($preview['unverified'] ?? false) {
            throw ValidationException::withMessages([
                'inventory' => $preview['unverified_message'] ?: 'Shopify inventory could not be verified. An API failure is not treated as zero inventory.',
            ]);
        }
        if (($preview['warnings'] ?? []) !== []) {
            throw ValidationException::withMessages([
                'inventory' => ManualStockTransaction::ON_HAND_BLOCKED,
            ]);
        }
    }

    public function loadOrderLinesFromRecord(): void
    {
        $record = $this->record ?? null;
        if (! $record instanceof ManualStockTransaction) {
            return;
        }
        $record->load('items');
        $this->orderLines = $record->items->map(fn ($item): array => [
            'product_id' => $item->product_id,
            'variant_id' => $item->variant_id,
            'sku' => $item->sku,
            'product_title' => $item->product_title,
            'quantity' => (int) $item->quantity,
            'last_valid_quantity' => (int) $item->quantity,
        ])->all();
        $this->forgetOrderAuthorisation();
        $this->refreshOrderInventory();
    }

    public function persistOrderLines(ManualStockTransaction $record): void
    {
        if ($record->impacts()->where('status', 'completed')->exists()) {
            throw ValidationException::withMessages(['orderLines' => 'This order has already changed inventory and its products cannot be rebuilt.']);
        }
        $record->items()->delete();
        foreach ($this->orderLines as $line) {
            $record->items()->create([
                'product_id' => $line['product_id'],
                'variant_id' => $line['variant_id'] ?? null,
                'product_title' => $line['product_title'] ?? 'Product',
                'sku' => $line['sku'] ?? null,
                'quantity' => (int) $line['quantity'],
            ]);
        }
        if ($record->processing_mode !== ManualStockTransaction::MODE_DEFERRED) {
            return;
        }
        $service = app(ManualStockTransactionService::class);
        try {
            $service->prepare($record->fresh(), auth()->id());
        } catch (Throwable) {
            // A deferred order is saved even when Shopify cannot be read. Deduction is a later, explicit action.
        }
        $service->markPendingDeduction($record->fresh());
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function replaceOrderLines(array $lines): void
    {
        $this->normalisingOrderLines = true;
        $this->orderLines = array_values($lines);
        $this->normaliseOrderLines();
        $this->normalisingOrderLines = false;
        $this->forgetOrderAuthorisation();
        $this->refreshOrderInventory();
    }

    private function orderLineConfirmationSignature(): string
    {
        $rows = [];
        foreach ($this->orderLines as $line) {
            if (! is_array($line)) {
                continue;
            }
            $rows[] = [
                'product_id' => (int) ($line['product_id'] ?? 0),
                'variant_id' => (int) ($line['variant_id'] ?? 0),
                'sku' => trim((string) ($line['sku'] ?? '')),
                'quantity' => (int) ($line['quantity'] ?? 0),
            ];
        }

        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    private function normaliseOrderLines(): void
    {
        foreach ($this->orderLines as $index => $line) {
            $quantity = $line['quantity'] ?? null;
            if (is_int($quantity) || (is_string($quantity) && preg_match('/^[1-9]\d*$/', $quantity) === 1)) {
                $this->orderLines[$index]['quantity'] = (int) $quantity;
                $this->orderLines[$index]['last_valid_quantity'] = (int) $quantity;

                continue;
            }
            $this->orderLines[$index]['quantity'] = (int) ($line['last_valid_quantity'] ?? 1);
            $this->addError('orderLines.'.$index.'.quantity', 'Quantity must be a positive whole number.');
        }
    }
}
