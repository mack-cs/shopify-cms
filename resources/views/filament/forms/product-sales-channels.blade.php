@php
    $record = $getRecord();
@endphp
@if ($record)
    @livewire(\App\Livewire\ProductSalesChannels::class, ['productId' => $record->id], key('product-sales-channels-'.$record->id))
@endif
