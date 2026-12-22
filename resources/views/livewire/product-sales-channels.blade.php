<div class="sales-channels" wire:key="sales-channels-{{ $productId }}">
    <style>
        .sales-channels { border: 1px solid #e5e7eb; border-radius: 12px; padding: 16px; background: #fff; }
        .sales-channels h3 { margin: 0; font-size: 16px; font-weight: 600; color: #111827; }
        .sales-channels .sales-channels-meta { margin-top: 4px; color: #6b7280; font-size: 13px; }
        .sales-channels .sales-channels-list { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; }
        .sales-channels .sales-channels-chip { border-radius: 999px; background: #f3f4f6; color: #111827; padding: 4px 10px; font-size: 13px; }
        .sales-channels .sales-channels-actions { margin-top: 14px; display: flex; gap: 8px; align-items: center; }
        .sales-channels button { border-radius: 8px; padding: 8px 12px; font-size: 13px; font-weight: 600; }
        .sales-channels .sales-channels-primary { background: #111827; color: #fff; }
        .sales-channels .sales-channels-secondary { background: #fff; color: #111827; border: 1px solid #d1d5db; }
        .sales-channels .sales-channels-error { margin-top: 10px; color: #b91c1c; font-size: 13px; }
        .sales-channels .sales-channels-success { margin-top: 10px; color: #047857; font-size: 13px; }
        .sales-channels-modal { position: fixed; inset: 0; background: rgba(17, 24, 39, 0.45); display: flex; align-items: center; justify-content: center; z-index: 50; padding: 16px; }
        .sales-channels-dialog { width: min(520px, 100%); background: #fff; border-radius: 12px; padding: 20px; }
        .sales-channels-row { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 10px 0; border-bottom: 1px solid #f3f4f6; }
        .sales-channels-row span { font-size: 14px; color: #111827; }
        .sales-channels-row small { display: block; color: #6b7280; }
    </style>

    <h3>Sales Channels</h3>
    <p class="sales-channels-meta">
        @if ($loading)
            Loading sales channels from Shopify…
        @else
            {{ count($selected) }} selected
            @if ($status !== '')
                · Shopify status {{ $status }}
            @endif
        @endif
    </p>

    @if (! $loading)
        <div class="sales-channels-list">
            @forelse (collect($channels)->where('published', true) as $channel)
                <span class="sales-channels-chip">{{ $channel['name'] }}{{ ! empty($channel['live']) ? '' : ' · not live' }}</span>
            @empty
                <span class="sales-channels-meta">No sales channels are selected.</span>
            @endforelse
        </div>
    @endif

    @if ($error !== '' && ! $modalOpen)
        <p class="sales-channels-error">{{ $error }}</p>
    @endif
    @if ($message !== '')
        <p class="sales-channels-success">{{ $message }}</p>
    @endif

    <div class="sales-channels-actions">
        <button type="button" class="sales-channels-primary" wire:click="openModal" wire:loading.attr="disabled" wire:target="openModal">
            <span wire:loading.remove wire:target="openModal">Manage publishing</span>
            <span wire:loading wire:target="openModal">Loading…</span>
        </button>
    </div>

    @if ($modalOpen)
        <div class="sales-channels-modal" role="dialog" aria-modal="true" aria-label="Manage publishing">
            <div class="sales-channels-dialog">
                <h3>Manage publishing</h3>
                <p class="sales-channels-meta">Channels are read from Shopify. Saving changes only the channels you switch. Product status stays {{ $status !== '' ? $status : 'unchanged' }}. A draft product can be assigned to a channel, and Shopify keeps that assignment unpublished until the product is activated.</p>
                <div class="sales-channels-actions">
                    <button type="button" class="sales-channels-secondary" wire:click="selectAll">Select all</button>
                    <button type="button" class="sales-channels-secondary" wire:click="deselectAll">Deselect all</button>
                </div>
                @foreach ($channels as $channel)
                    <label class="sales-channels-row">
                        <span>
                            {{ $channel['name'] }}
                            @if (! $channel['available'])
                                <small>This channel is no longer available. Leave it selected to keep the current assignment.</small>
                            @endif
                        </span>
                        <input type="checkbox" value="{{ $channel['id'] }}" wire:model="selected" @checked(in_array($channel['id'], $selected, true)) @disabled(! $channel['available'] && ! in_array($channel['id'], $selected, true))>
                    </label>
                @endforeach
                @if ($error !== '')
                    <p class="sales-channels-error">{{ $error }}</p>
                @endif
                <div class="sales-channels-actions">
                    <button type="button" class="sales-channels-secondary" wire:click="cancel" @disabled($saving)>Cancel</button>
                    @if ($canManage)
                        <button type="button" class="sales-channels-primary" wire:click="save" wire:loading.attr="disabled" wire:target="save" @disabled($saving)>
                            <span wire:loading.remove wire:target="save">Save changes</span>
                            <span wire:loading wire:target="save">Saving…</span>
                        </button>
                    @endif
                </div>
                @if (! $canManage)
                    <p class="sales-channels-error">Shopify product permission is required to change sales channels.</p>
                @endif
            </div>
        </div>
    @endif
</div>
