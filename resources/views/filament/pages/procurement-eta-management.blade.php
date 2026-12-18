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
    $bulkReady = count($selectedIds) > 0 && preg_match('/^(?:\d{4}-\d{2}-\d{2}|\d{2}\/\d{2}\/\d{4})$/', trim($bulkDate)) === 1;
    $cards = [
        'overdue' => 'Overdue',
        'due_today' => 'Due today',
        'upcoming' => 'Upcoming — next 7 days',
        'total' => 'Total requiring attention',
    ];
@endphp

<x-filament-panels::page>
    <style>
        [x-cloak] { display: none !important; }
        .eta-wrap { display: grid; gap: 10px; }
        .eta-note { color: #44403c; font-size: 13px; line-height: 1.4; margin: 0; }
        .eta-cards { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 8px; }
        .eta-card { border: 1px solid #e7e5e4; border-radius: 8px; padding: 8px 10px; background: #fff; }
        .eta-card strong { display: block; font-size: 12px; font-weight: 650; }
        .eta-card span { display: block; margin-top: 2px; font-size: 18px; font-variant-numeric: tabular-nums; }
        .eta-card small { color: #57534e; font-size: 11px; }
        .eta-card.overdue { border-color: #fecaca; background: #fff; }
        .eta-card.today { border-color: #fde68a; background: #fff; }
        .eta-toolbar, .eta-bulk { display: flex; flex-wrap: wrap; gap: 8px; align-items: end; }
        .eta-toolbar label, .eta-bulk label, .eta-confirm label { display: grid; gap: 2px; font-size: 11px; color: #44403c; }
        .eta-toolbar input, .eta-toolbar select, .eta-bulk input, .eta-confirm input, .eta-confirm textarea {
            border: 1px solid #d6d3d1; border-radius: 6px; padding: 4px 6px; font-size: 12px; background: #fff;
        }
        .eta-table-scroll { max-height: calc(100vh - 250px); overflow: auto; border: 1px solid #d6d3d1; border-radius: 8px; background: #fff; }
        .eta-table { width: max-content; min-width: 100%; border-collapse: separate; border-spacing: 0; font-size: 12px; }
        .eta-table th { position: sticky; top: 0; z-index: 3; background: #fafaf9; text-align: left; font-size: 11px; font-weight: 650; padding: 4px 6px; border-bottom: 1px solid #d6d3d1; white-space: nowrap; }
        .eta-table td { padding: 9px 6px; border-bottom: 1px solid #f5f5f4; vertical-align: middle; background: #fff; line-height: 1.25; }
        .eta-table tr.overdue td:first-child { box-shadow: inset 3px 0 0 #e11d48; }
        .eta-table tr.due_today td:first-child { box-shadow: inset 3px 0 0 #d97706; }
        .eta-product { min-width: 240px; max-width: 340px; }
        .eta-num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; width: 1%; }
        .eta-sku { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; white-space: nowrap; }
        .eta-pill { display: inline-block; border-radius: 999px; padding: 0 5px; font-size: 10px; font-weight: 650; line-height: 16px; }
        .eta-pill.overdue { background: #fee2e2; color: #991b1b; }
        .eta-pill.due_today { background: #fef3c7; color: #92400e; }
        .eta-pill.upcoming { background: #dbeafe; color: #1e3a8a; }
        .eta-pill.active { background: #dcfce7; color: #14532d; }
        .eta-pill.draft { background: #e0e7ff; color: #312e81; }
        .eta-date { display: inline-flex; align-items: center; gap: 4px; min-height: 26px; position: relative; }
        .eta-date-text { width: 6.5rem; height: 26px; padding: 0 4px; font-size: 12px; border: 1px solid #d6d3d1; border-radius: 4px; background: #fff; }
        .eta-date-native { width: 22px; height: 26px; padding: 0; border: 0; background: transparent; cursor: pointer; }
        .eta-date-native::-webkit-datetime-edit, .eta-date-native::-webkit-inner-spin-button { display: none; }
        .eta-calendar { width: 26px; height: 26px; display: inline-flex; align-items: center; justify-content: center; padding: 0; border: 1px solid #d6d3d1; border-radius: 4px; background: #fff; color: #44403c; cursor: pointer; }
        .eta-calendar svg { width: 16px; height: 16px; display: block; }
        .eta-date-picker { position: absolute; width: 1px; height: 1px; opacity: 0; pointer-events: none; }
        .eta-confirm .eta-date-text, .eta-bulk .eta-date-text { width: 6.5rem; height: 26px; padding: 0 6px; }
        .eta-confirm button.eta-calendar, .eta-bulk button.eta-calendar { width: 26px; height: 26px; padding: 0; background: #fff; border-color: #d6d3d1; color: #44403c; }
        .eta-saving { font-size: 10px; color: #57534e; white-space: nowrap; }
        .eta-menu { position: relative; }
        .eta-menu-button { width: 28px; height: 26px; border: 1px solid #d6d3d1; background: #fff; border-radius: 4px; cursor: pointer; font-size: 16px; line-height: 1; }
        .eta-menu-list { position: fixed; z-index: 30; min-width: 168px; background: #fff; border: 1px solid #d6d3d1; border-radius: 6px; box-shadow: 0 8px 20px rgba(0,0,0,.08); display: grid; padding: 4px; }
        .eta-menu-list button { border: 0; background: #fff; text-align: left; padding: 6px 8px; font-size: 12px; border-radius: 4px; cursor: pointer; }
        .eta-menu-list button:hover { background: #fafaf9; }
        .eta-bulk button, .eta-confirm button { border: 1px solid #d6d3d1; background: #fff; border-radius: 6px; padding: 4px 8px; font-size: 12px; cursor: pointer; }
        .eta-bulk button.primary, .eta-confirm button.primary { background: #b45309; border-color: #b45309; color: #fff; }
        .eta-bulk button:disabled, .eta-confirm button:disabled { opacity: .45; cursor: not-allowed; }
        .eta-confirm { border: 1px solid #fdba74; background: #fff7ed; border-radius: 8px; padding: 10px; display: grid; gap: 8px; }
        .eta-confirm table { width: 100%; border-collapse: collapse; font-size: 12px; background: #fff; }
        .eta-confirm th, .eta-confirm td { border-bottom: 1px solid #f5f5f4; padding: 4px 6px; text-align: left; }
        .eta-empty { padding: 16px; color: #57534e; font-size: 13px; }
        @media (max-width: 900px) { .eta-cards { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    </style>

    <div class="eta-wrap">
        <p class="eta-note">
            Choosing a complete date saves that purchase-order line. Dates are shown as DD/MM/YYYY.
            Select lines to give them one ETA, then use Update selected. Update whole PO asks for one new ETA and applies it to every outstanding Active or Draft product on that order.
            Close PO lists every outstanding line, including archived products, before anything is cancelled.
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

        @if (is_array($pending))
            @php
                $wholeOrder = (bool) ($pending['whole_order'] ?? false);
            @endphp
            <div class="eta-confirm" @if ($wholeOrder) x-data="{ eta: '' }" @endif>
                <strong>
                    {{ $pending['action'] === 'eta' ? ($wholeOrder ? 'Update the whole purchase order' : 'Confirm the ETA change') : ($pending['action'] === 'close' ? 'Confirm purchase order closure' : 'Confirm outstanding cancellation') }}
                    — {{ count($pending['rows']) }} order {{ count($pending['rows']) === 1 ? 'line' : 'lines' }}
                </strong>
                <p class="eta-note">{{ $pending['message'] ?? '' }}</p>
                @if ($wholeOrder)
                    <label>
                        New ETA for this purchase order
                        <span class="eta-date">
                            <input type="text" class="eta-date-text" x-model="eta" maxlength="10" placeholder="DD/MM/YYYY" autocomplete="off" aria-label="New ETA for this purchase order">
                            <button type="button" class="eta-calendar" aria-label="Open calendar for this purchase order"
                                x-on:click="
                                    const parts = (eta || '').trim().split('/');
                                    if (parts.length === 3 && parts[2].length === 4) $refs.picker.value = parts[2] + '-' + parts[1] + '-' + parts[0];
                                    if ($refs.picker.showPicker) { $refs.picker.showPicker(); } else { $refs.picker.click(); }
                                ">
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3.75 8.25h16.5M4.5 5.25h15a1.5 1.5 0 0 1 1.5 1.5v12a1.5 1.5 0 0 1-1.5 1.5h-15a1.5 1.5 0 0 1-1.5-1.5v-12a1.5 1.5 0 0 1 1.5-1.5Z" />
                                </svg>
                            </button>
                            <input x-ref="picker" type="date" class="eta-date-picker" tabindex="-1" min="{{ $today }}" aria-hidden="true"
                                x-on:change="
                                    const parts = ($event.target.value || '').split('-');
                                    if (parts.length === 3 && parts[0].length === 4) eta = parts[2] + '/' + parts[1] + '/' + parts[0];
                                ">
                        </span>
                    </label>
                @endif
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
                                    <td>
                                        @if ($wholeOrder)
                                            <span x-text="eta.trim() === '' ? '—' : eta"></span>
                                        @else
                                            {{ \Illuminate\Support\Carbon::parse($pending['date'])->format('d/m/Y') }}
                                        @endif
                                    </td>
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
                <div>
                    @if ($wholeOrder)
                        <button type="button" class="primary" wire:click="confirmPending(eta)" x-bind:disabled="eta.trim().length !== 10">Confirm and save</button>
                    @else
                        <button type="button" class="primary" wire:click="confirmPending">Confirm and save</button>
                    @endif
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
            <label>ETA for selected lines
                <span class="eta-date" x-data>
                    <input x-ref="text" type="text" class="eta-date-text" wire:model.live.debounce.400ms="bulkDate" maxlength="10" placeholder="DD/MM/YYYY" aria-label="ETA for selected lines">
                    <button type="button" class="eta-calendar" aria-label="Open calendar for selected lines"
                        x-on:click="
                            const parts = ($refs.text.value || '').trim().split('/');
                            if (parts.length === 3 && parts[2].length === 4) $refs.picker.value = parts[2] + '-' + parts[1] + '-' + parts[0];
                            if ($refs.picker.showPicker) { $refs.picker.showPicker(); } else { $refs.picker.click(); }
                        ">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3.75 8.25h16.5M4.5 5.25h15a1.5 1.5 0 0 1 1.5 1.5v12a1.5 1.5 0 0 1-1.5 1.5h-15a1.5 1.5 0 0 1-1.5-1.5v-12a1.5 1.5 0 0 1 1.5-1.5Z" />
                        </svg>
                    </button>
                    <input x-ref="picker" type="date" class="eta-date-picker" tabindex="-1" min="{{ $today }}" aria-hidden="true"
                        x-on:change="
                            const parts = ($event.target.value || '').split('-');
                            if (parts.length === 3 && parts[0].length === 4) {
                                $refs.text.value = parts[2] + '/' + parts[1] + '/' + parts[0];
                                $refs.text.dispatchEvent(new Event('input', { bubbles: true }));
                            }
                        ">
                </span>
            </label>
            <button type="button" class="primary" wire:click="saveBulk(@js($bulkTokens))" @disabled(! $bulkReady)>Update {{ count($selectedIds) }} selected</button>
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
                        <th>ETA</th>
                        <th>ETA status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        @php
                            $display = $row['eta_display'] === '—' ? '' : $row['eta_display'];
                        @endphp
                        <tr wire:key="eta-line-{{ $row['line_id'] }}-{{ $row['updated_at'] }}" class="{{ $row['category'] }}">
                            <td><input type="checkbox" value="{{ $row['line_id'] }}" wire:model.live="selected"></td>
                            <td class="eta-sku">{{ $row['sku'] }}</td>
                            <td class="eta-product">{{ $row['product_name'] }}</td>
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
                            <td>
                                <div class="eta-date"
                                    wire:key="eta-input-{{ $row['line_id'] }}-{{ $row['updated_at'] }}"
                                    x-data="{
                                        saved: @js($display),
                                        iso: @js($row['eta'] ?? ''),
                                        busy: false,
                                        restore() {
                                            this.$refs.text.value = this.saved;
                                            if (this.$refs.picker) this.$refs.picker.value = this.iso || '';
                                        },
                                        async commit(value) {
                                            const text = (value || '').trim();
                                            const iso = /^\d{4}-\d{2}-\d{2}$/.test(text);
                                            const local = /^\d{2}\/\d{2}\/\d{4}$/.test(text);
                                            if (!iso && !local) {
                                                this.restore();
                                                return;
                                            }
                                            const display = iso ? text.slice(8, 10) + '/' + text.slice(5, 7) + '/' + text.slice(0, 4) : text;
                                            if (display === this.saved || this.busy) {
                                                this.$refs.text.value = this.saved;
                                                return;
                                            }
                                            this.busy = true;
                                            this.$refs.text.value = display;
                                            const ok = await $wire.saveLineDate({{ (int) $row['line_id'] }}, text, @js($row['updated_at']));
                                            this.busy = false;
                                            if (!ok) this.restore();
                                        }
                                    }">
                                    <input x-ref="text" type="text" class="eta-date-text" maxlength="10" inputmode="numeric" placeholder="DD/MM/YYYY"
                                        value="{{ $display }}" aria-label="ETA for {{ $row['sku'] }}" :disabled="busy"
                                        x-on:change="commit($event.target.value)">
                                    <input x-ref="picker" type="date" class="eta-date-native" min="{{ $today }}" value="{{ $row['eta'] }}"
                                        aria-label="Open calendar for {{ $row['sku'] }}" :disabled="busy"
                                        x-on:change="commit($event.target.value)">
                                    <span class="eta-saving" x-show="busy" x-cloak>Saving</span>
                                </div>
                            </td>
                            <td><span class="eta-pill {{ $row['category'] }}">{{ $row['category_label'] }}</span></td>
                            <td>
                                <div class="eta-menu" x-data="{ open: false, top: 0, left: 0 }" x-on:click.outside="open = false" x-on:keydown.escape.window="open = false">
                                    <button type="button" class="eta-menu-button" aria-label="Actions for {{ $row['sku'] }}" x-on:click="
                                        const rect = $el.getBoundingClientRect();
                                        const menuHeight = 112;
                                        const below = rect.bottom + 4;
                                        top = below + menuHeight > window.innerHeight ? Math.max(8, rect.top - menuHeight - 4) : below;
                                        left = Math.max(8, rect.right - 168);
                                        open = !open;
                                    ">⋯</button>
                                    <div class="eta-menu-list" x-show="open" x-cloak x-bind:style="`top:${top}px;left:${left}px`">
                                        <button type="button" x-on:click="open = false" wire:click="requestWholeOrder({{ $row['line_id'] }})">Update whole PO</button>
                                        <button type="button" x-on:click="open = false" wire:click="requestCancel({{ $row['line_id'] }})">Cancel outstanding</button>
                                        <button type="button" x-on:click="open = false" wire:click="requestClose({{ $row['order_id'] }})">Close PO</button>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="12" class="eta-empty">No outstanding purchase order lines need attention for this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</x-filament-panels::page>
