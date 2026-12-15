@php
    $preview = $orderPage->inventoryPreview;
    $lines = $preview['lines'] ?? [];
    $historical = $orderPage->orderIsHistorical();
    $productCount = count($orderPage->orderLines);
    $unitCount = collect($orderPage->orderLines)->sum(fn ($line) => (int) ($line['quantity'] ?? 0));
@endphp

<div class="manual-order-products">
    <div class="mo-upload-block">
        <div
            class="mo-upload"
            role="group"
            aria-label="Upload order products"
            x-data="{ name: '', dragging: false, uploading: false, progress: 0 }"
            x-on:click="if (! $event.target.closest('button')) $refs.orderFile.click()"
            x-on:dragover.prevent="dragging = true"
            x-on:dragleave.prevent="dragging = false"
            x-on:drop.prevent="
                dragging = false;
                const dropped = $event.dataTransfer.files;
                if (! dropped.length) return;
                const transfer = new DataTransfer();
                transfer.items.add(dropped[0]);
                $refs.orderFile.files = transfer.files;
                $refs.orderFile.dispatchEvent(new Event('change', { bubbles: true }));
            "
            x-on:livewire-upload-start.window="uploading = true; progress = 0"
            x-on:livewire-upload-progress.window="progress = $event.detail.progress"
            x-on:livewire-upload-finish.window="uploading = false; progress = 100"
            x-on:livewire-upload-error.window="uploading = false; progress = 0"
            x-bind:class="{ 'is-dragging': dragging, 'is-uploading': uploading }"
        >
            <input
                x-ref="orderFile"
                type="file"
                wire:model="orderFile"
                accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                x-on:change="name = $event.target.files[0]?.name || name"
            />
            <span class="mo-upload-mark" aria-hidden="true">
                <x-filament::icon icon="heroicon-o-table-cells" />
            </span>
            <span class="mo-upload-copy">
                <span class="mo-upload-title">Upload order products</span>
                <span class="mo-upload-hint" x-show="! uploading" x-cloak wire:loading.remove wire:target="orderFile">
                    <span x-show="! name" x-cloak>Drag and drop a CSV or Excel file here.</span>
                    <span class="mo-filename" x-show="name" x-cloak x-text="name"></span>
                </span>
                <span class="mo-upload-status" x-show="uploading" x-cloak x-text="`Uploading ${progress}%`"></span>
                <span class="mo-upload-status" x-show="! uploading" x-cloak wire:loading wire:target="orderFile">Reading the file…</span>
            </span>
            <button type="button" class="mo-browse" x-on:click="$refs.orderFile.click()">
                <x-filament::icon icon="heroicon-o-arrow-up-tray" />
                <span>Browse files</span>
            </button>
            <span class="mo-upload-progress" x-show="uploading" x-cloak>
                <span x-bind:style="`width: ${progress}%`"></span>
            </span>
        </div>
        <p class="mo-upload-help">Supported formats: CSV, XLSX · Required columns: SKU, Quantity</p>
    </div>

    @if ($orderPage->importErrors !== [])
        <div class="mo-errors" role="alert">
            <strong>The file could not be imported.</strong>
            <ul>
                @foreach ($orderPage->importErrors as $error)
                    <li>{{ $error['message'] }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($orderPage->importChoiceRequired)
        <div class="mo-choice">
            <p>This order already has products. Append the imported rows to the list, or replace the list. Existing products are kept until you choose.</p>
            <div>
                <button type="button" wire:click="applyPendingImport('append')">Append</button>
                <button type="button" wire:click="applyPendingImport('replace')">Replace</button>
                <button type="button" class="mo-quiet" wire:click="cancelPendingImport">Cancel import</button>
            </div>
        </div>
    @endif

    <div class="mo-items-head">
        <h3>Order items</h3>
        <span>{{ $productCount }} {{ $productCount === 1 ? 'product' : 'products' }} · {{ $unitCount }} {{ $unitCount === 1 ? 'unit' : 'units' }}</span>
    </div>

    @if ($orderPage->orderLines === [])
        <p class="mo-empty">No products yet. Upload a file or search for a product below.</p>
    @else
        <div class="mo-table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>SKU</th>
                        <th>Product</th>
                        <th>Order qty</th>
                        <th>On hand</th>
                        <th>Available</th>
                        <th>Committed</th>
                        <th>Reserved</th>
                        <th>On hand after</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($orderPage->orderLines as $index => $line)
                        @php
                            $detail = $lines[$index] ?? [];
                            $status = $detail['status'] ?? ($historical ? 'historical' : 'pending');
                            $remaining = $detail['projected_remaining'] ?? null;
                            $onHand = $detail['shopify_on_hand'] ?? null;
                            $available = $detail['shopify_available'] ?? null;
                            $committed = $detail['shopify_committed'] ?? null;
                            $reserved = $detail['shopify_reserved'] ?? null;
                            $blank = $historical;
                        @endphp
                        <tr class="{{ $status === 'insufficient' ? 'is-short' : '' }}">
                            <td class="mo-sku">{{ $line['sku'] ?: '—' }}</td>
                            <td>
                                <div>{{ $line['product_title'] ?: 'Product' }}</div>
                                @if (! $historical && ! empty($detail['message']))
                                    <div class="mo-sub">{{ $detail['message'] }}</div>
                                @endif
                            </td>
                            <td>
                                <input
                                    type="number"
                                    min="1"
                                    step="1"
                                    inputmode="numeric"
                                    aria-label="Order quantity for {{ $line['sku'] ?: 'product' }}"
                                    wire:model.blur="orderLines.{{ $index }}.quantity"
                                />
                            </td>
                            <td class="mo-num">{{ $blank || $onHand === null ? '—' : $onHand }}</td>
                            <td class="mo-num">{{ $blank || $available === null ? '—' : $available }}</td>
                            <td class="mo-num">{{ $blank || $committed === null ? '—' : $committed }}</td>
                            <td class="mo-num">{{ $blank || $reserved === null ? '—' : $reserved }}</td>
                            <td class="mo-num {{ is_int($remaining) && $remaining < 0 ? 'is-negative' : (is_int($remaining) ? 'is-positive' : '') }}">
                                {{ $blank || $remaining === null ? '—' : $remaining }}
                            </td>
                            <td>
                                @switch($status)
                                    @case('ok') <span class="mo-pill is-ok">In stock</span> @break
                                    @case('insufficient') <span class="mo-pill is-bad">Insufficient</span> @break
                                    @case('unverified') <span class="mo-pill is-wait">Unverified</span> @break
                                    @case('invalid') <span class="mo-pill is-bad">Invalid</span> @break
                                    @case('historical') <span class="mo-pill">Historical</span> @break
                                    @default <span class="mo-pill">Checking</span>
                                @endswitch
                            </td>
                            <td>
                                <button type="button" class="mo-remove" wire:click="removeOrderLine({{ $index }})">Remove</button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="mo-add">
        <label>
            <span>Add product</span>
            <input type="search" wire:model.live.debounce.300ms="productSearch" wire:keydown.enter.prevent placeholder="Search by product name or SKU" />
        </label>
        @if ($orderPage->productMatches() !== [])
            <div class="mo-matches">
                @foreach ($orderPage->productMatches() as $match)
                    <button type="button" wire:click="addOrderProduct({{ $match['id'] }})">{{ $match['label'] }}</button>
                @endforeach
            </div>
        @endif
    </div>
</div>

<style>
    .manual-order-products { display: flex; flex-direction: column; gap: 16px; }
    .mo-upload-block { display: flex; flex-direction: column; gap: 8px; }
    .mo-upload { position: relative; display: flex; align-items: center; gap: 14px; box-sizing: border-box; height: 84px; padding: 14px 16px; border: 1px dashed #d4d4d8; border-radius: 12px; background: #fff; cursor: pointer; overflow: hidden; transition: border-color .15s ease, background-color .15s ease; }
    .mo-upload:hover { border-color: #a1a1aa; background: #fafafa; }
    .mo-upload.is-dragging { border-color: rgb(var(--primary-600)); background: rgb(var(--primary-50)); }
    .mo-upload input { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
    .mo-upload-mark { width: 40px; height: 40px; flex: none; display: inline-flex; align-items: center; justify-content: center; border-radius: 10px; background: #f4f4f5; color: #52525b; }
    .mo-upload-mark svg { width: 20px; height: 20px; }
    .mo-upload-copy { display: flex; flex-direction: column; justify-content: center; gap: 2px; min-width: 0; flex: 1; }
    .mo-upload-title { font-size: 14px; font-weight: 600; line-height: 1.25; color: #18181b; }
    .mo-upload-hint, .mo-upload-help, .mo-upload-status, .mo-filename, .mo-empty, .mo-sub { color: #71717a; }
    .mo-upload-hint, .mo-filename, .mo-upload-status { font-size: 13px; line-height: 1.3; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .mo-filename { font-weight: 600; color: #18181b; }
    .mo-upload-help { margin: 0; font-size: 13px; line-height: 1.4; }
    .mo-browse { margin-left: auto; flex: none; display: inline-flex; align-items: center; justify-content: center; gap: 6px; height: 36px; padding: 0 12px; border: 1px solid #d4d4d8; border-radius: 8px; background: #fff; color: #18181b; font-size: 14px; font-weight: 600; line-height: 1; box-shadow: 0 1px 2px rgba(24, 24, 27, .05); cursor: pointer; }
    .mo-browse svg { width: 16px; height: 16px; color: #3f3f46; }
    .mo-browse:hover { background: #fafafa; border-color: #a1a1aa; }
    .mo-upload-progress { position: absolute; left: 16px; right: 16px; bottom: 7px; height: 3px; border-radius: 999px; background: #e4e4e7; overflow: hidden; }
    .mo-upload-progress span { display: block; height: 100%; background: rgb(var(--primary-600)); }
    .mo-items-head { display: flex; justify-content: space-between; gap: 12px; align-items: baseline; }
    .mo-items-head h3 { margin: 0; font-size: 14px; font-weight: 600; color: #111827; }
    .mo-items-head span { color: #6b7280; font-size: 13px; }
    .mo-table-wrap { overflow-x: auto; }
    .manual-order-products table { width: 100%; border-collapse: collapse; font-size: 14px; }
    .manual-order-products th { text-align: left; font-size: 12px; font-weight: 500; color: #6b7280; padding: 8px 10px; border-bottom: 1px solid #e5e7eb; }
    .manual-order-products td { padding: 10px; border-bottom: 1px solid #f3f4f6; vertical-align: middle; color: #111827; }
    .manual-order-products tr.is-short { background: #fff7ed; }
    .mo-sku { font-weight: 600; }
    .mo-num { text-align: right; font-variant-numeric: tabular-nums; }
    .mo-num.is-positive { color: #15803d; font-weight: 600; }
    .mo-num.is-negative { color: #dc2626; font-weight: 600; }
    .manual-order-products input[type="number"], .manual-order-products input[type="search"] { width: 88px; border: 1px solid #e5e7eb; border-radius: 8px; padding: 6px 8px; }
    .mo-add input[type="search"] { width: min(100%, 360px); }
    .mo-add { display: flex; flex-direction: column; gap: 8px; }
    .mo-add label { display: flex; flex-direction: column; gap: 6px; font-size: 13px; font-weight: 600; color: #374151; }
    .mo-matches { display: flex; flex-direction: column; gap: 4px; max-width: 480px; }
    .mo-matches button, .mo-choice button { text-align: left; border: 1px solid #e5e7eb; background: #fff; border-radius: 8px; padding: 8px 10px; cursor: pointer; }
    .mo-pill { display: inline-flex; border-radius: 999px; padding: 2px 8px; font-size: 12px; background: #f3f4f6; color: #374151; }
    .mo-pill.is-ok { background: #dcfce7; color: #166534; }
    .mo-pill.is-bad { background: #fee2e2; color: #b91c1c; }
    .mo-pill.is-wait { background: #fef3c7; color: #92400e; }
    .mo-remove { border: 0; background: transparent; color: #b91c1c; cursor: pointer; font-size: 13px; }
    .mo-errors { border: 1px solid #fecaca; background: #fef2f2; color: #7f1d1d; border-radius: 12px; padding: 12px 14px; }
    .mo-errors ul { margin: 8px 0 0; padding-left: 18px; }
    .mo-choice { border: 1px solid #e5e7eb; border-radius: 12px; padding: 12px 14px; background: #f9fafb; }
    .mo-choice div { display: flex; gap: 8px; flex-wrap: wrap; }
    .mo-choice .mo-quiet { background: transparent; }
</style>
