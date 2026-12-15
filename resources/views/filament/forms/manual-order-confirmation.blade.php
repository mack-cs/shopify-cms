@php
    use App\Models\ManualStockTransaction;
    $preview = $orderPage->inventoryPreview;
    $warnings = $preview['warnings'] ?? [];
    $historical = $orderPage->orderIsHistorical();
    $immediate = $orderPage->orderIsImmediate();
    $deferred = $orderPage->orderIsDeferred();
    $overrideError = $orderPage->getErrorBag()->first('override');
    $inventoryError = $orderPage->getErrorBag()->first('inventory');
@endphp

<div class="mo-decision">
    @if (! $historical && ($preview['unverified'] ?? false))
        <div class="mo-unverified" role="alert">
            <strong>Shopify inventory could not be verified.</strong>
            <p>
                @if ($immediate)
                    Immediate processing stays blocked until Shopify answers. This failure is not treated as zero stock.
                @elseif ($deferred)
                    This order can still be saved. Inventory is checked again when the deduction is processed later.
                @else
                    Select order processing after Shopify inventory can be read. This failure is not treated as zero stock.
                @endif
            </p>
            @if ($inventoryError)
                <p class="mo-field-error">{{ $inventoryError }}</p>
            @endif
            <button type="button" wire:click="refreshOrderInventory">Refresh Shopify inventory</button>
        </div>
    @endif

    @if (! $historical && $warnings !== [] && ($immediate || $deferred))
        <div class="{{ $immediate ? 'mo-warning' : 'mo-note' }}" @if ($immediate) role="alert" @endif>
            <div class="mo-warning-title">
                @if ($immediate)
                    <x-filament::icon icon="heroicon-o-exclamation-triangle" />
                @endif
                <span>Insufficient Shopify inventory</span>
            </div>
            <p>{{ ManualStockTransaction::ON_HAND_BLOCKED }}</p>
            <div class="mo-short-table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>SKU</th>
                            <th>On-hand inventory</th>
                            <th>Requested deduction</th>
                            <th>Shortfall</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($warnings as $warning)
                            <tr>
                                <td class="mo-sku">{{ $warning['sku'] }}</td>
                                <td class="mo-num">{{ $warning['on_hand'] }}</td>
                                <td class="mo-num">{{ $warning['quantity'] }}</td>
                                <td class="mo-num is-negative">{{ $warning['shortfall'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <button type="button" wire:click="refreshOrderInventory">Refresh Shopify inventory</button>
            @if ($deferred)
                <p>This order can still be saved without deducting Shopify inventory. The on-hand check runs again when the deduction is processed.</p>
            @endif
            @if ($overrideError || $inventoryError)
                <p class="mo-field-error" role="alert">{{ $inventoryError ?: $overrideError }}</p>
            @endif
        </div>
    @endif
</div>

<style>
    .mo-decision { display: flex; flex-direction: column; gap: 12px; }
    .mo-decision:empty { display: none; }
    .mo-warning, .mo-note, .mo-unverified { border-radius: 12px; padding: 14px 16px; }
    .mo-warning { border: 1px solid #f59e0b; background: #fffbeb; color: #111827; }
    .mo-note { border: 1px solid #e5e7eb; background: #f9fafb; color: #111827; }
    .mo-unverified { border: 1px solid #fecaca; background: #fef2f2; color: #7f1d1d; }
    .mo-warning-title { display: flex; align-items: center; gap: 8px; font-weight: 700; }
    .mo-warning-title svg { width: 18px; height: 18px; color: #d97706; }
    .mo-short-table-wrap { overflow-x: auto; margin-top: 10px; }
    .mo-short-table-wrap table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .mo-short-table-wrap th { text-align: left; font-size: 12px; font-weight: 600; color: #6b7280; padding: 6px 8px; border-bottom: 1px solid #f3e8c8; white-space: nowrap; }
    .mo-note .mo-short-table-wrap th { border-bottom-color: #e5e7eb; }
    .mo-short-table-wrap td { padding: 6px 8px; border-bottom: 1px solid rgba(245, 158, 11, 0.25); color: #111827; vertical-align: middle; }
    .mo-note .mo-short-table-wrap td { border-bottom-color: #f3f4f6; }
    .mo-short-table-wrap .mo-sku { font-weight: 600; white-space: nowrap; }
    .mo-short-table-wrap .mo-num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .mo-short-table-wrap .mo-num.is-negative { color: #dc2626; font-weight: 700; }
    .mo-question { margin: 12px 0 8px; font-weight: 700; }
    .mo-confirm { display: flex; gap: 10px; align-items: flex-start; }
    .mo-confirm input { margin-top: 2px; width: 16px; height: 16px; flex: none; accent-color: rgb(var(--primary-600)); }
    .mo-field-error { margin: 8px 0 0; color: #dc2626; font-size: 14px; font-weight: 600; }
    .mo-unverified button, .mo-warning button, .mo-note button { margin-top: 8px; border: 1px solid #d4d4d8; background: #fff; border-radius: 8px; padding: 8px 10px; cursor: pointer; }
    .mo-unverified p, .mo-note p { margin: 8px 0 0; }
</style>
