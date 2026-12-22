<?php

use App\Contracts\ShopifyGraphqlGateway;
use App\Livewire\ProductSalesChannels;
use App\Models\ChangeLog;
use App\Models\Import;
use App\Models\Product;
use App\Models\User;
use App\Services\Shopify\ProductSalesChannelService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    $db = DB::connection();
    if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
        throw new RuntimeException('Sales channel tests require in-memory SQLite.');
    }
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    Permission::findOrCreate('shopify.push_products');
    Permission::findOrCreate('product.edit');
    $this->channelUser = User::factory()->create();
    $this->channelUser->givePermissionTo(['shopify.push_products', 'product.edit']);
    $this->actingAs($this->channelUser);
    $import = Import::create([
        'created_by' => $this->channelUser->id,
        'filename' => 'sales-channels.csv',
        'mode' => 'overwrite',
        'status' => 'ready',
    ]);
    $this->channelProduct = Product::withoutEvents(fn () => Product::create([
        'import_id' => $import->id,
        'shopify_id' => 'gid://shopify/Product/382',
        'status' => 'draft',
        'title' => 'Test_1 gold',
        'handle' => 'test_1',
    ]));
    $this->published = [];
    $this->status = 'DRAFT';
    $this->mutations = [];
    $this->rejectPublish = false;
    $this->confirmReadback = true;
    bindSalesChannelGateway($this);
});

it('lists sales channels from Shopify and publishes only the changed channel', function (): void {
    $result = app(ProductSalesChannelService::class)->apply(
        $this->channelProduct,
        ['gid://shopify/Publication/1'],
        $this->channelUser,
    );

    expect($result['ok'])->toBeTrue()
        ->and($this->mutations)->toBe(['publishablePublish'])
        ->and($this->published)->toBe(['gid://shopify/Publication/1'])
        ->and($this->status)->toBe('DRAFT')
        ->and($this->channelProduct->fresh()->status)->toBe('draft');

    $log = ChangeLog::query()->where('source', 'sales_channels')->first();
    expect($log)->not->toBeNull()
        ->and($log->changed_by)->toBe($this->channelUser->id)
        ->and($log->product_id)->toBe($this->channelProduct->id)
        ->and($log->new_value)->toContain('confirmed')
        ->and($log->new_value)->toContain('Online Store');
});

it('changes several channels and leaves an unchanged channel published', function (): void {
    $this->published = ['gid://shopify/Publication/1', 'gid://shopify/Publication/2'];

    $result = app(ProductSalesChannelService::class)->apply(
        $this->channelProduct,
        ['gid://shopify/Publication/1', 'gid://shopify/Publication/5'],
        $this->channelUser,
    );

    expect($result['ok'])->toBeTrue()
        ->and($this->mutations)->toBe(['publishablePublish', 'publishableUnpublish'])
        ->and($this->published)->toEqualCanonicalizing(['gid://shopify/Publication/1', 'gid://shopify/Publication/5']);
});

it('does not report success when Shopify rejects the update or the readback differs', function (): void {
    $this->rejectPublish = true;
    $rejected = app(ProductSalesChannelService::class)->apply(
        $this->channelProduct,
        ['gid://shopify/Publication/1'],
        $this->channelUser,
    );
    expect($rejected['ok'])->toBeFalse()
        ->and($rejected['message'])->toContain('rejected')
        ->and($this->published)->toBe([]);

    $this->rejectPublish = false;
    $this->confirmReadback = false;
    $unconfirmed = app(ProductSalesChannelService::class)->apply(
        $this->channelProduct,
        ['gid://shopify/Publication/1'],
        $this->channelUser,
    );
    expect($unconfirmed['ok'])->toBeFalse()
        ->and($unconfirmed['message'])->toContain('did not confirm');
});

it('opens the publishing modal from Shopify and cancels without changing channels', function (): void {
    $this->published = ['gid://shopify/Publication/2'];

    Livewire::test(ProductSalesChannels::class, ['productId' => $this->channelProduct->id])
        ->assertSee('Sales Channels')
        ->assertSee('Point of Sale')
        ->call('openModal')
        ->assertSet('modalOpen', true)
        ->assertSee('Leigh Avenue Headless')
        ->assertSeeHtml('value="gid://shopify/Publication/2" wire:model="selected" checked')
        ->set('selected', ['gid://shopify/Publication/1'])
        ->call('cancel')
        ->assertSet('modalOpen', false)
        ->assertSet('selected', ['gid://shopify/Publication/2']);

    expect($this->mutations)->toBe([])
        ->and($this->published)->toBe(['gid://shopify/Publication/2']);
});

it('saves a draft product channel selection and keeps the draft status', function (): void {
    Livewire::test(ProductSalesChannels::class, ['productId' => $this->channelProduct->id])
        ->call('openModal')
        ->call('selectAll')
        ->call('save')
        ->assertSet('modalOpen', false)
        ->assertSee('Shopify confirmed the sales channel assignments')
        ->assertSee('DRAFT');

    expect($this->status)->toBe('DRAFT')
        ->and($this->published)->toHaveCount(5)
        ->and($this->channelProduct->fresh()->status)->toBe('draft');
});

function bindSalesChannelGateway(object $test): void
{
    $gateway = Mockery::mock(ShopifyGraphqlGateway::class);
    $gateway->shouldReceive('graphql')->andReturnUsing(function (string $query, array $variables = []) use ($test): array {
        if (str_contains($query, 'SalesChannelCatalog')) {
            return ['publications' => ['nodes' => [
                ['id' => 'gid://shopify/Publication/1', 'name' => 'Online Store'],
                ['id' => 'gid://shopify/Publication/2', 'name' => 'Point of Sale'],
                ['id' => 'gid://shopify/Publication/3', 'name' => 'Facebook & Instagram'],
                ['id' => 'gid://shopify/Publication/4', 'name' => 'Google & YouTube'],
                ['id' => 'gid://shopify/Publication/5', 'name' => 'Leigh Avenue Headless'],
            ], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]]];
        }
        if (str_contains($query, 'ProductSalesChannels')) {
            $ids = $test->confirmReadback || $test->mutations === [] ? $test->published : [];

            return ['product' => [
                'status' => $test->status,
                'resourcePublicationsV2' => [
                    'nodes' => array_map(fn (string $id): array => [
                        'isPublished' => $test->status === 'ACTIVE',
                        'publication' => ['id' => $id, 'name' => $id],
                    ], $ids),
                    'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
                ],
            ]];
        }
        if (str_contains($query, 'publishablePublish')) {
            $test->mutations[] = 'publishablePublish';
            if ($test->rejectPublish) {
                return ['publishablePublish' => ['userErrors' => [['message' => 'Shopify rejected the sales channel update.']]]];
            }
            foreach ((array) ($variables['input'] ?? []) as $input) {
                $test->published[] = $input['publicationId'];
            }
            $test->published = array_values(array_unique($test->published));

            return ['publishablePublish' => ['userErrors' => []]];
        }
        if (str_contains($query, 'publishableUnpublish')) {
            $test->mutations[] = 'publishableUnpublish';
            $remove = array_column((array) ($variables['input'] ?? []), 'publicationId');
            $test->published = array_values(array_diff($test->published, $remove));

            return ['publishableUnpublish' => ['userErrors' => []]];
        }

        throw new RuntimeException('Unexpected Shopify sales channel query.');
    });
    app()->instance(ShopifyGraphqlGateway::class, $gateway);
}
