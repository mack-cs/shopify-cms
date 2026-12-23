@php
    $canUpdate = app(\App\Services\InventoryAccessService::class)->canUpdateInventory(auth()->user());
@endphp
<div class="fi-ta-ctn overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
    <div class="border-b border-gray-200 px-4 py-3 dark:border-white/10">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">SKU-only supplier orders</h3>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">These purchase orders are saved against SKUs that do not have a Shopify product yet. Search the SKU or order ID, then open the order, amend it, or finish the draft in New Products.</p>
    </div>
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-left text-xs font-medium uppercase text-gray-500 dark:bg-white/5 dark:text-gray-400">
                <tr>
                    <th class="px-4 py-2">SKU</th>
                    <th class="px-4 py-2">Order ID</th>
                    <th class="px-4 py-2">Ordered</th>
                    <th class="px-4 py-2">Outstanding</th>
                    <th class="px-4 py-2">ETA</th>
                    <th class="px-4 py-2">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($lines as $line)
                    <tr>
                        <td class="px-4 py-2 font-medium text-gray-950 dark:text-white">{{ $line->sku }}</td>
                        <td class="px-4 py-2">{{ $line->order?->order_number ?: 'Legacy order' }}</td>
                        <td class="px-4 py-2">{{ $line->quantity_ordered }}</td>
                        <td class="px-4 py-2">{{ $line->planningOutstandingQuantity() }}</td>
                        <td class="px-4 py-2">{{ $line->eta_date?->format('d/m/Y') ?: '-' }}</td>
                        <td class="px-4 py-2">
                            <div class="flex flex-wrap gap-2">
                                @if ($line->supplier_order_id)
                                    <x-filament::button size="xs" color="gray" wire:click="mountAction('viewSkuOnlySupplierOrder', {{ \Illuminate\Support\Js::from(['order' => $line->supplier_order_id]) }})">
                                        Order Details
                                    </x-filament::button>
                                @endif
                                @if ($canUpdate)
                                    <x-filament::button size="xs" color="warning" wire:click="mountAction('amendSkuOnlySupplierOrder', {{ \Illuminate\Support\Js::from(['line' => $line->id]) }})">
                                        Amend
                                    </x-filament::button>
                                    <x-filament::button size="xs" color="danger" wire:click="mountAction('cancelSkuOnlySupplierOrder', {{ \Illuminate\Support\Js::from(['line' => $line->id]) }})">
                                        Cancel
                                    </x-filament::button>
                                @endif
                                @if ($line->new_product_draft_id && \App\Filament\Resources\NewProductDraftResource::canEdit($line->draft))
                                    <x-filament::button size="xs" color="info" tag="a" href="{{ \App\Filament\Resources\NewProductDraftResource::getUrl('edit', ['record' => $line->new_product_draft_id]) }}">
                                        Open Draft
                                    </x-filament::button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
