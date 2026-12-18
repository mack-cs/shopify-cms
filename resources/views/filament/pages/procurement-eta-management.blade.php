@php
    $summary = $this->summary();
    $rows = $this->rows();
    $today = $this->today();
    $selectedIds = array_map('intval', $selected);
    $bulkTokens = [];
    foreach ($rows as $row) {
        if (in_array((int) $row['line_id'], $selectedIds, true)) {
            $bulkTokens[(int) $row['line_id']] = $row['updated_at'];
        }
    }
    $cards = [
        'overdue' => 'Overdue',
        'due_today' => 'Due today',
        'upcoming' => 'Upcoming — next 7 days',
        'total' => 'Total requiring attention',
    ];
@endphp

<x-filament-panels::page>
    <style>
        .eta-wrap { display: grid; gap: 12px; }
        .eta-note { color: #44403c; font-size: 13px; line-height: 1.45; margin: 0; }
        .eta-cards { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 8px; }
        .eta-card { border: 1px solid #e7e5e4; border-radius: 8px; padding: 8px 10px; background: #fff; }
        .eta-card strong { display: block; font-size: 12px; font-weight: 650; }
        .eta-card span { display: block; margin-top: 2px; font-size: 18px; font-variant-numeric: tabular-nums; }
        .eta-card small { color: #57534e; font-size: 11px; }
        .eta-card.overdue { border-color: #fecaca; background: #fef2f2; }
        .eta-card.today { border-color: #fde68a; background: #fffbeb; }
        .eta-toolbar, .eta-bulk { display: flex; flex-wrap: wrap; gap: 8px; align-items: end; }
        .eta-toolbar label, .eta-bulk label, .eta-confirm label { display: grid; gap: 2px; font-size: 11px; color: #44403c; }
        .eta-toolbar input, .eta-toolbar select, .eta-bulk input, .eta-confirm input, .eta-confirm textarea, .eta-table input[type="date"] {
            border: 1px solid #d6d3d1; border-radius: 6px; padding: 4px 6px; font-size: 12px; background: #fff;
        }
        .eta-table-scroll { max-height: calc(100vh - 320px); overflow: auto; border: 1px solid #d6d3d1; border-radius: 8px; background: #fff; }
        .eta-table { width: 100%; border-collapse: collapse; font-size: 12px; }
        .eta-table th { position: sticky; top: 0; background: #fafaf9; text-align: left; font-size: 11px; padding: 6px; border-bottom: 1px solid #d6d3d1; white-space: nowrap; }
        .eta-table td { padding: 4px 6px; border-bottom: 1px solid #f5f5f4; vertical-align: middle; }
        .eta-table tr.overdue { background: #fff1f2; }
        .eta-table tr.due_today { background: #fffbeb; }
        .eta-num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .eta-sku { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; white-space: nowrap; }
        .eta-pill { display: inline-block; border-radius: 999px; padding: 1px 6px; font-size: 11px; font-weight: 650; }
        .eta-pill.overdue { background: #fecaca; color: #7f1d1d; }
        .eta-pill.due_today { background: #fde68a; color: #78350f; }
        .eta-pill.upcoming { background: #dbeafe; color: #1e3a8a; }
        .eta-pill.active { background: #dcfce7; color: #14532d; }
        .eta-pill.draft { background: #e0e7ff; color: #312e81; }
        .eta-actions { display: flex; flex-wrap: wrap; gap: 4px; }
        .eta-actions button, .eta-bulk button, .eta-confirm button {
            border: 1px solid #d6d3d1; background: #fff; border-radius: 6px; padding: 3px 6px; font-size: 11px; cursor: pointer;
        }
        .eta-actions button.primary, .eta-bulk button.primary, .eta-confirm button.primary { background: #b45309; border-color: #b45309; color: #fff; }
        .eta-actions button.danger, .eta-confirm button.danger { background: #fff; color: #991b1b; border-color: #fecaca; }
        .eta-confirm { border: 1px solid #fdba74; background: #fff7ed; border-radius: 8px; padding: 10px; display: grid; gap: 8px; }
        .eta-confirm table { width: 100%; border-collapse: collapse; font-size: 12px; background: #fff; }
        .eta-confirm th, .eta-confirm td { border-bottom: 1px solid #f5f5f4; padding: 4px 6px; text-align: left; }
        .eta-empty { padding: 16px; color: #57534e; font-size: 13px; }
        @media (max-width: 900px) { .eta-cards { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    </style>

    <div class="eta-wrap">
        <p class="eta-note">
            Expected arrival dates stay on the purchase order lines. Saving one row changes only that SKU.
            Select lines across purchase orders to give them one ETA.             Use “Whole PO” when every outstanding Active or Draft product on that order should move together. Archived lines are left unchanged by an ETA update.
            Close PO lists every outstanding line on the order, including archived products, before anything is cancelled.
            The list is rebuilt from procurement records, using {{ config('procurement.timezone') }}.
            @unless ($this->syncEnabled())
                Shopify Next ETA synchronisation is turned off, so a saved date is not marked as synchronised.
            @endunless
        </p>

        <div class="eta-cards">
            @foreach ($cards as $key => $label)
                <div class="eta-card {{ $key === 'overdue' ? 'overdue' : ($key === 'due_today' ? 'today' : '') }}">
                    <strong>{{ $label }}</strong>
                    <span>{{ $summary[$key]['products'] }}</span>
                    <small>{{ $summary[$key]['products'] === 1 ? 'product' : 'products' }} · {{ $summary[$key]['lines'] }} order {{ $summary[$key]['lines'] === 1 ? 'line' : 'lines' }}</small>
                </div>
            @endforeach
        </div>
        <p class="eta-note">Counts follow the product status filter. A product with more than one open purchase order is counted once in the total and once in each card it matches.</p>

        @if (is_array($pending))
            <div class="eta-confirm">
                <strong>
                    {{ $pending['action'] === 'eta' ? 'Confirm the ETA change' : ($pending['action'] === 'close' ? 'Confirm purchase order closure' : 'Confirm outstanding cancellation') }}
                    — {{ count($pending['rows']) }} order {{ count($pending['rows']) === 1 ? 'line' : 'lines' }}
                </strong>
                <p class="eta-note">{{ $pending['message'] ?? '' }}</p>
                <table>
                    <thead>
                        <tr>
                            <th>SKU</th>
                            <th>Product</th>
                            <th>Status</th>
                            <th>Purchase order</th>
                            <th>Outstanding</th>
                            <th>Current ETA</th>
                            @if (($pending['action'] ?? '') === 'eta')
                                <th>New ETA</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($pending['rows'] as $row)
                            <tr>
                                <td class="eta-sku">{{ $row['sku'] }}</td>
                                <td>{{ $row['product_name'] }}</td>
                                <td>{{ $row['product_status_label'] }}</td>
                                <td>{{ $row['order_number'] }}</td>
                                <td class="eta-num">{{ $row['outstanding'] }}</td>
                                <td>{{ $row['eta_display'] }}</td>
                                @if (($pending['action'] ?? '') === 'eta')
                                    <td>{{ \Illuminate\Support\Carbon::parse($pending['date'])->format('d/m/Y') }}</td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if (in_array($pending['action'], ['cancel', 'close'], true))
                    <label>
                        Reason
                        <textarea wire:model="reason" rows="2" placeholder="Why is this stock no longer expected?"></textarea>
                    </label>
                @endif
                <div class="eta-actions">
                    <button type="button" class="primary" wire:click="confirmPending">Confirm and save</button>
                    <button type="button" wire:click="cancelPending">Back</button>
                </div>
            </div>
        @endif

        <div class="eta-toolbar">
            <label>Search
                <input type="search" wire:model.live.debounce.300ms="search" placeholder="SKU, product or PO">
            </label>
            <label>ETA
                <select wire:model.live="category">
                    <option value="all">Overdue, today and upcoming</option>
                    <option value="overdue">Overdue</option>
                    <option value="due_today">Due today</option>
                    <option value="upcoming">Upcoming</option>
                </select>
            </label>
            <label>Stock
                <select wire:model.live="stock">
                    <option value="all">In stock and out of stock</option>
                    <option value="in_stock">In stock</option>
                    <option value="out_of_stock">Out of stock</option>
                </select>
            </label>
            <label>Product status
                <select wire:model.live="productStatus">
                    <option value="active_draft">Active &amp; Draft</option>
                    <option value="active">Active</option>
                    <option value="draft">Draft</option>
                </select>
            </label>
            <label>Sort
                <select wire:model.live="sort">
                    <option value="oldest">Oldest ETA first</option>
                    <option value="newest">Newest ETA first</option>
                </select>
            </label>
        </div>

        <div class="eta-bulk">
            <label>New ETA for selected lines
                <input type="date" wire:model="bulkDate" min="{{ $today }}">
            </label>
            <button type="button" class="primary" wire:click="saveBulk(@js($bulkTokens))">Update {{ count($selectedIds) }} selected</button>
        </div>

        <div class="eta-table-scroll">
            <table class="eta-table">
                <thead>
                    <tr>
                        <th></th>
                        <th>SKU</th>
                        <th>Product name</th>
                        <th>Status</th>
                        <th>Purchase order</th>
                        <th class="eta-num">Current stock</th>
                        <th class="eta-num">Ordered</th>
                        <th class="eta-num">Received</th>
                        <th class="eta-num">Outstanding</th>
                        <th>Current ETA</th>
                        <th>New ETA</th>
                        <th>ETA status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        <tr wire:key="eta-line-{{ $row['line_id'] }}" class="{{ $row['category'] }}">
                            <td><input type="checkbox" value="{{ $row['line_id'] }}" wire:model.live="selected"></td>
                            <td class="eta-sku">{{ $row['sku'] }}</td>
                            <td>{{ $row['product_name'] }}</td>
                            <td><span class="eta-pill {{ $row['product_status'] }}">{{ $row['product_status_label'] }}</span></td>
                            <td>
                                @if ($row['order_url'])
                                    <a href="{{ $row['order_url'] }}">{{ $row['order_number'] }}</a>
                                @else
                                    {{ $row['order_number'] }}
                                @endif
                            </td>
                            <td class="eta-num">{{ $row['stock'] }}</td>
                            <td class="eta-num">{{ $row['quantity_ordered'] }}</td>
                            <td class="eta-num">{{ $row['quantity_received'] }}</td>
                            <td class="eta-num">{{ $row['outstanding'] }}</td>
                            <td>{{ $row['eta_display'] }}</td>
                            <td><input type="date" min="{{ $today }}" wire:model="draftDates.{{ $row['line_id'] }}"></td>
                            <td><span class="eta-pill {{ $row['category'] }}">{{ $row['category_label'] }}</span></td>
                            <td>
                                <div class="eta-actions">
                                    <button type="button" class="primary" wire:click="saveLine({{ $row['line_id'] }}, @js($row['updated_at']), false)">Save</button>
                                    <button type="button" wire:click="saveLine({{ $row['line_id'] }}, @js($row['updated_at']), true)">Whole PO</button>
                                    <button type="button" class="danger" wire:click="requestCancel({{ $row['line_id'] }})">Cancel outstanding</button>
                                    <button type="button" class="danger" wire:click="requestClose({{ $row['order_id'] }})">Close PO</button>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="13" class="eta-empty">No outstanding purchase order lines need attention for this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</x-filament-panels::page>
