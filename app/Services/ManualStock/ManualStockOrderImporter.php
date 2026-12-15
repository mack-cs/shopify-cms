<?php

namespace App\Services\ManualStock;

use App\Models\Product;
use App\Models\Variant;
use App\Services\ManualStockTransactionService;
use RuntimeException;
use Throwable;

class ManualStockOrderImporter
{
    public const TEMPLATE = "SKU,Quantity\nLRB0004,5\nLRB0150,3\nLRB0132,2\n";

    public function __construct(
        private readonly TabularFile $files,
        private readonly ManualStockTransactionService $orders,
    ) {}

    /**
     * Read an order file without creating a transaction or changing inventory.
     *
     * @return array{lines: list<array{product_id:int,variant_id:int|null,sku:string,product_title:string,quantity:int,last_valid_quantity:int}>, errors: list<array{row:int|null,sku:?string,message:string}>}
     */
    public function import(string $path, ?string $filename = null): array
    {
        try {
            $rows = $this->files->rows($path, $filename);
        } catch (Throwable $exception) {
            return ['lines' => [], 'errors' => [['row' => null, 'sku' => null, 'message' => $exception->getMessage()]]];
        }

        $headerIndex = null;
        $skuColumn = null;
        $quantityColumn = null;
        foreach ($rows as $index => $row) {
            if ($this->blank($row)) {
                continue;
            }
            $headers = array_map(fn ($value): string => strtolower(trim($value)), $row);
            $sku = array_search('sku', $headers, true);
            $quantity = array_search('quantity', $headers, true);
            if ($sku !== false && $quantity !== false) {
                $headerIndex = $index;
                $skuColumn = (int) $sku;
                $quantityColumn = (int) $quantity;
                break;
            }
            break;
        }
        if ($headerIndex === null || $skuColumn === null || $quantityColumn === null) {
            return ['lines' => [], 'errors' => [['row' => 1, 'sku' => null, 'message' => 'The file must include SKU and Quantity columns.']]];
        }

        $errors = [];
        $quantities = [];
        $labels = [];
        foreach ($rows as $index => $row) {
            if ($index <= $headerIndex || $this->blank($row)) {
                continue;
            }
            $rowNumber = $index + 1;
            $sku = trim((string) ($row[$skuColumn] ?? ''));
            $rawQuantity = trim((string) ($row[$quantityColumn] ?? ''));
            if ($sku === '' && $rawQuantity === '') {
                continue;
            }
            if ($sku === '') {
                $errors[] = ['row' => $rowNumber, 'sku' => null, 'message' => "Row {$rowNumber} is missing a SKU."];

                continue;
            }
            $quantity = $this->quantity($rawQuantity);
            if ($quantity === null) {
                $errors[] = ['row' => $rowNumber, 'sku' => $sku, 'message' => "Row {$rowNumber} has an invalid quantity for {$sku}. Quantity must be a positive whole number."];

                continue;
            }
            $quantities[$sku] = ($quantities[$sku] ?? 0) + $quantity;
            $labels[$sku] = $rowNumber;
        }

        if ($quantities === [] && $errors === []) {
            $errors[] = ['row' => null, 'sku' => null, 'message' => 'The file has no product rows.'];
        }
        if ($errors !== []) {
            return ['lines' => [], 'errors' => $errors];
        }

        $lines = [];
        foreach ($quantities as $sku => $quantity) {
            $resolved = $this->resolveSku($sku, $quantity, $labels[$sku]);
            if (isset($resolved['error'])) {
                $errors[] = $resolved['error'];

                continue;
            }
            $lines[] = $resolved['line'];
        }

        if ($errors !== []) {
            return ['lines' => [], 'errors' => $errors];
        }

        return ['lines' => $lines, 'errors' => []];
    }

    /**
     * @param  list<array<string, mixed>>  $existing
     * @param  list<array<string, mixed>>  $incoming
     * @return list<array<string, mixed>>
     */
    public function merge(array $existing, array $incoming, string $mode): array
    {
        if ($mode === 'replace') {
            return array_values($incoming);
        }

        $merged = [];
        foreach ([...$existing, ...$incoming] as $line) {
            $sku = (string) ($line['sku'] ?? '');
            if ($sku !== '' && isset($merged[$sku])) {
                $merged[$sku]['quantity'] = (int) $merged[$sku]['quantity'] + (int) $line['quantity'];
                $merged[$sku]['last_valid_quantity'] = $merged[$sku]['quantity'];

                continue;
            }
            $key = $sku !== '' ? $sku : 'product:'.(int) ($line['product_id'] ?? count($merged));
            $merged[$key] = $line;
        }

        return array_values($merged);
    }

    /**
     * @return array{line: array{product_id:int,variant_id:int|null,sku:string,product_title:string,quantity:int,last_valid_quantity:int}}|array{error: array{row:int|null,sku:?string,message:string}}
     */
    private function resolveSku(string $sku, int $quantity, int $row): array
    {
        $variants = Variant::query()->with('product')->where('sku', $sku)->get()
            ->filter(fn (Variant $variant): bool => $variant->sku === $sku)
            ->values();
        if ($variants->isEmpty()) {
            return ['error' => ['row' => $row, 'sku' => $sku, 'message' => "Unknown SKU {$sku}."]];
        }

        $active = $variants->filter(fn (Variant $variant): bool => strtolower(trim((string) ($variant->product?->status ?? ''))) === 'active');
        if ($active->isEmpty()) {
            return ['error' => ['row' => $row, 'sku' => $sku, 'message' => "SKU {$sku} is not on an active product."]];
        }
        if ($active->count() > 1 || $active->pluck('product_id')->unique()->count() > 1) {
            return ['error' => ['row' => $row, 'sku' => $sku, 'message' => "SKU {$sku} matches more than one product."]];
        }

        /** @var Product|null $product */
        $product = $active->first()?->product;
        if (! $product instanceof Product) {
            return ['error' => ['row' => $row, 'sku' => $sku, 'message' => "Unknown SKU {$sku}."]];
        }

        try {
            $resolved = $this->orders->resolvePurchasedProduct($product);
        } catch (RuntimeException $exception) {
            return ['error' => ['row' => $row, 'sku' => $sku, 'message' => $exception->getMessage()]];
        }

        $variant = $resolved['variant'];

        return ['line' => [
            'product_id' => $product->id,
            'variant_id' => $variant?->id,
            'sku' => (string) ($variant?->sku ?: $sku),
            'product_title' => $product->title,
            'quantity' => $quantity,
            'last_valid_quantity' => $quantity,
        ]];
    }

    /**
     * @param  list<string>  $row
     */
    private function blank(array $row): bool
    {
        return implode('', $row) === '';
    }

    private function quantity(string $raw): ?int
    {
        if ($raw === '') {
            return null;
        }
        if (preg_match('/^(\d+)\.0+$/', $raw, $matches) === 1) {
            $raw = $matches[1];
        }
        if (preg_match('/^[1-9]\d*$/', $raw) !== 1) {
            return null;
        }

        return (int) $raw;
    }
}
