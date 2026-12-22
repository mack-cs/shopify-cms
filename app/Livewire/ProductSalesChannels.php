<?php

namespace App\Livewire;

use App\Enums\PermissionEnum;
use App\Models\Product;
use App\Services\Shopify\ProductSalesChannelService;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class ProductSalesChannels extends Component
{
    public int $productId;

    public bool $loading = true;

    public bool $saving = false;

    public bool $modalOpen = false;

    public bool $canManage = false;

    public string $status = '';

    public string $message = '';

    public string $error = '';

    /** @var list<array{id:string,name:string,published:bool,available:bool}> */
    public array $channels = [];

    /** @var list<string> */
    public array $selected = [];

    public function mount(int $productId): void
    {
        $this->productId = $productId;
        $this->canManage = Auth::user()?->can(PermissionEnum::ShopifyPushProducts->value) ?? false;
        $this->refreshFromShopify();
    }

    public function openModal(): void
    {
        $this->message = '';
        $this->error = '';
        $this->refreshFromShopify();
        if ($this->error === '') {
            $this->selected = $this->publishedIds();
            $this->modalOpen = true;
        }
    }

    public function cancel(): void
    {
        $this->modalOpen = false;
        $this->selected = $this->publishedIds();
        $this->error = '';
    }

    public function selectAll(): void
    {
        $this->selected = collect($this->channels)
            ->filter(fn (array $channel): bool => $channel['available'] || $channel['published'])
            ->pluck('id')
            ->values()
            ->all();
    }

    public function deselectAll(): void
    {
        $this->selected = [];
    }

    public function save(ProductSalesChannelService $channels): void
    {
        if (! $this->canManage) {
            $this->error = 'Shopify product permission is required to change sales channels.';

            return;
        }
        $product = Product::query()->findOrFail($this->productId);
        $this->saving = true;
        $this->error = '';
        $this->message = '';
        try {
            $result = $channels->apply($product, $this->selected, Auth::user());
        } catch (\Throwable $exception) {
            $this->saving = false;
            $this->error = $exception->getMessage();

            return;
        }
        $this->saving = false;
        $this->applySnapshot($result['snapshot']);
        if (! $result['ok']) {
            $this->error = $result['message'];
            $this->selected = $this->publishedIds();

            return;
        }
        $this->message = $result['message'];
        $this->modalOpen = false;
    }

    public function render()
    {
        return view('livewire.product-sales-channels');
    }

    private function refreshFromShopify(): void
    {
        $this->loading = true;
        $this->error = '';
        $product = Product::query()->find($this->productId);
        if (! $product instanceof Product) {
            $this->loading = false;
            $this->error = 'Product not found.';

            return;
        }
        try {
            $this->applySnapshot(app(ProductSalesChannelService::class)->snapshot($product));
        } catch (\Throwable $exception) {
            $this->channels = [];
            $this->error = $this->friendly($exception);
        }
        $this->loading = false;
    }

    /** @param array<string, mixed> $snapshot */
    private function applySnapshot(array $snapshot): void
    {
        $this->status = (string) ($snapshot['status'] ?? '');
        $this->channels = array_values($snapshot['channels'] ?? []);
        $this->selected = $this->publishedIds();
    }

    /** @return list<string> */
    private function publishedIds(): array
    {
        return collect($this->channels)
            ->filter(fn (array $channel): bool => (bool) $channel['published'])
            ->pluck('id')
            ->values()
            ->all();
    }

    private function friendly(\Throwable $exception): string
    {
        $message = trim($exception->getMessage());
        if (str_contains(strtolower($message), 'access') || str_contains(strtolower($message), 'permission')) {
            return 'Shopify did not allow this app to read sales channels.';
        }

        return $message !== '' ? $message : 'Sales channels could not be loaded from Shopify.';
    }
}
