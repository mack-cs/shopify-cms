<?php

use App\Filament\Resources\ManualStockTransactionResource;
use App\Mail\ManualStockOrderAttentionMail;
use App\Mail\ManualStockOrderCompletedMail;
use App\Models\ManualStockTransaction;
use App\Models\NewProductDraft;
use App\Services\ManualStock\ManualStockOrderImporter;
use App\Services\ManualStock\ManualStockOrderNotifier;
use App\Services\ManualStockTransactionService;
use App\Services\Shopify\ShopifyInventoryAdjustmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

uses(RefreshDatabase::class);
require_once __DIR__.'/../Support/InventoryAuthorizationFixture.php';
require_once __DIR__.'/../Support/ManualStockFixture.php';

beforeEach(function (): void {
    $this->user = inventoryAuthorizedUser(['name' => 'Shona Mack', 'email' => 'creator@example.com']);
    $this->actingAs($this->user);
    config(['inventory_monitor.notification_cc' => ['team.one@example.com', 'team.two@example.com', 'creator@example.com']]);
});

it('sends one completion email to the creator and copies the inventory team after a positive on-hand deduction', function (): void {
    Mail::fake();
    $import = manualStockImport('notify-negative');
    $first = manualStockProduct($import, 'African Queen Gold Bracelet', 'LRB0004', 1401);
    $second = manualStockProduct($import, 'Mosi Gold Bracelet', 'LRB0150', 1402);
    $transaction = manualStockLive($first, 5);
    $transaction->update(['reference_number' => 'INV-11', 'recipient_name' => 'A Customer']);
    $transaction->items()->create(['product_id' => $second->id, 'product_title' => $second->title, 'sku' => 'LRB0150', 'quantity' => 3]);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturnUsing(function ($variant) {
        return $variant->sku === 'LRB0004' ? manualStockLevels(8, 8) : manualStockLevels(6, 6);
    });
    $shopify->shouldReceive('decreaseOnHand')->twice()->andReturn(['changes' => [['name' => 'on_hand', 'quantityAfterChange' => 3]]]);
    $service = new ManualStockTransactionService($shopify);
    $result = $service->process($service->prepare($transaction->fresh()), $this->user->id);

    expect($result->status)->toBe('completed')
        ->and($result->completion_notified_at)->not->toBeNull()
        ->and($result->completion_notification_error)->toBeNull();

    Mail::assertSentCount(1);
    Mail::assertSent(ManualStockOrderCompletedMail::class, function (ManualStockOrderCompletedMail $mail): bool {
        $html = $mail->render();

        return $mail->hasTo('creator@example.com')
            && $mail->hasCc('team.one@example.com')
            && $mail->hasCc('team.two@example.com')
            && ! $mail->hasCc('creator@example.com')
            && $mail->envelope()->subject === 'Manual Order INV-11 – Shopify Inventory Updated'
            && $mail->negativeRows === []
            && str_contains($html, 'Hi Shona Mack')
            && str_contains($html, 'A Customer')
            && str_contains($html, 'INV-11')
            && str_contains($html, 'Total products: 2')
            && str_contains($html, 'Total units: 8')
            && ! str_contains($html, 'Negative inventory')
            && str_contains($html, ManualStockTransactionResource::getUrl('view', ['record' => $mail->transaction]));
    });
});

it('notifies the creator and does not deduct when a stack component would make on-hand inventory negative', function (): void {
    Mail::fake();
    $import = manualStockImport('notify-stack');
    $component = manualStockProduct($import, 'Karoo Stone Silver Bracelet', 'LRB0132', 1403);
    $stack = manualStockProduct($import, 'Gift Stack', 'STACK11', 1404);
    NewProductDraft::create(['title' => $stack->title, 'handle' => $stack->handle, 'shopify_id' => $stack->shopify_id, 'sku' => 'STACK11',
        'bundle_product_ids' => [$component->id], 'bundle_component_quantities' => [['product_id' => $component->id, 'quantity' => 2]]]);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(1, 1));
    $shopify->shouldNotReceive('decreaseOnHand');
    $service = new ManualStockTransactionService($shopify);
    $transaction = manualStockLive($stack, 2);
    $transaction->update(['reference_number' => 'STACK-11']);

    expect(fn () => $service->process($service->prepare($transaction->fresh()), $this->user->id))
        ->toThrow(RuntimeException::class, ManualStockTransaction::ON_HAND_BLOCKED);

    Mail::assertNotSent(ManualStockOrderCompletedMail::class);
    Mail::assertSent(ManualStockOrderAttentionMail::class, function (ManualStockOrderAttentionMail $mail): bool {
        return $mail->hasTo('creator@example.com')
            && ! $mail->hasCc('team.one@example.com')
            && str_contains($mail->render(), ManualStockTransaction::ON_HAND_BLOCKED);
    });
    expect($transaction->fresh()->impacts->where('status', 'completed'))->toHaveCount(0);
});

it('omits the negative inventory section when confirmed Shopify quantities stay at zero or above', function (): void {
    Mail::fake();
    $product = manualStockProduct(manualStockImport('notify-positive'), 'Positive Bracelet', 'POS11', 1405);
    $reads = 0;
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturnUsing(function () use (&$reads) {
        $reads++;

        return $reads < 3 ? manualStockLevels(8, 8) : manualStockLevels(6, 6);
    });
    $shopify->shouldReceive('decreaseOnHand')->once()->andReturn(['changes' => [['name' => 'on_hand', 'quantityAfterChange' => 6]]]);
    $service = new ManualStockTransactionService($shopify);
    $transaction = manualStockLive($product, 2);
    $transaction->update(['reference_number' => 'POS-11']);
    $service->process($service->prepare($transaction->fresh()));

    Mail::assertSent(ManualStockOrderCompletedMail::class, function (ManualStockOrderCompletedMail $mail): bool {
        $html = $mail->render();

        return $mail->negativeRows === []
            && str_contains($html, 'completed in Shopify')
            && str_contains($html, 'Total products: 1')
            && str_contains($html, 'Total units: 2')
            && ! str_contains($html, 'Negative inventory')
            && ! str_contains($html, 'action required');
    });
});

it('does not send a completion email for an upload, a pending order, a historical order, or a failed deduction', function (): void {
    Mail::fake();
    $product = manualStockProduct(manualStockImport('notify-silent'), 'Silent Bracelet', 'SIL11', 1406);
    $path = tempnam(sys_get_temp_dir(), 'order').'.csv';
    file_put_contents($path, "SKU,Quantity\nSIL11,1\n");
    app(ManualStockOrderImporter::class)->import($path, 'order.csv');
    Mail::assertNothingSent();

    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(1, 1));
    $shopify->shouldReceive('decreaseOnHand')->once()->andThrow(new RuntimeException('Shopify unavailable'));
    $service = new ManualStockTransactionService($shopify);

    $pending = manualStockLive($product, 2);
    $pending->update(['processing_mode' => ManualStockTransaction::MODE_DEFERRED]);
    $service->markPendingDeduction($service->prepare($pending->fresh()));
    Mail::assertNothingSent();

    $historical = $service->process($service->prepare(historicalTransaction([[$product, 1]])));
    expect($historical->is_historical)->toBeTrue()->and($historical->completion_notified_at)->toBeNull();

    $failed = manualStockLive($product, 1);
    $failedResult = $service->process($service->prepare($failed));
    expect($failedResult->status)->toBe('failed')->and($failedResult->completion_notified_at)->toBeNull();
    Mail::assertNotSent(ManualStockOrderCompletedMail::class);
    Mail::assertSent(ManualStockOrderAttentionMail::class, 1);
});

it('sends the completion email only after a deferred order is fully deducted', function (): void {
    Mail::fake();
    $product = manualStockProduct(manualStockImport('notify-deferred'), 'Deferred Bracelet', 'DEF11', 1407);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(9, 9));
    $shopify->shouldReceive('decreaseOnHand')->once()->andReturn(['changes' => [['name' => 'on_hand', 'quantityAfterChange' => 8]]]);
    app()->instance(ShopifyInventoryAdjustmentService::class, $shopify);
    $service = app(ManualStockTransactionService::class);
    $transaction = manualStockLive($product, 1);
    $transaction->update(['processing_mode' => ManualStockTransaction::MODE_DEFERRED, 'reference_number' => 'DEF-11']);
    $pending = $service->markPendingDeduction($service->prepare($transaction->fresh()));
    Mail::assertNothingSent();

    $result = $service->deductOutstanding($pending, $this->user->id, false, null);

    expect($result->status)->toBe('completed');
    Mail::assertSentCount(1);
    Mail::assertSent(ManualStockOrderCompletedMail::class, fn (ManualStockOrderCompletedMail $mail): bool => $mail->envelope()->subject === 'Manual Order DEF-11 – Shopify Inventory Updated');
});

it('does not send another email when a completed order is processed again or reopened', function (): void {
    Mail::fake();
    $product = manualStockProduct(manualStockImport('notify-once'), 'Once Bracelet', 'ONCE11', 1408);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(5, 5));
    $shopify->shouldReceive('decreaseOnHand')->once()->andReturn(['createdAt' => 'now']);
    $service = new ManualStockTransactionService($shopify);
    $transaction = manualStockLive($product, 1);
    $completed = $service->process($service->prepare($transaction));
    $service->process($completed);
    app(ManualStockOrderNotifier::class)->sendIfCompleted($completed->fresh());

    $this->withoutMiddleware()->get(ManualStockTransactionResource::getUrl('view', ['record' => $completed]))->assertOk();

    Mail::assertSentCount(1);
    expect($completed->fresh()->completion_notified_at)->not->toBeNull();
});

it('does not email a partially completed order until the outstanding deduction succeeds', function (): void {
    Mail::fake();
    $import = manualStockImport('notify-partial');
    $first = manualStockProduct($import, 'Partial First', 'PAR11A', 1409);
    $second = manualStockProduct($import, 'Partial Second', 'PAR11B', 1410);
    $transaction = manualStockLive($first, 1);
    $transaction->items()->create(['product_id' => $second->id, 'product_title' => $second->title, 'sku' => 'PAR11B', 'quantity' => 1]);
    $attempts = 0;
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(6, 6));
    $shopify->shouldReceive('decreaseOnHand')->withArgs(fn ($variant) => $variant->sku === 'PAR11A')->once()->andReturn(['createdAt' => 'now']);
    $shopify->shouldReceive('decreaseOnHand')->withArgs(fn ($variant) => $variant->sku === 'PAR11B')->twice()->andReturnUsing(function () use (&$attempts) {
        $attempts++;
        if ($attempts === 1) {
            throw new RuntimeException('Shopify unavailable');
        }

        return ['createdAt' => 'now'];
    });
    $service = new ManualStockTransactionService($shopify);
    $partial = $service->process($service->prepare($transaction));
    expect($partial->status)->toBe('partially_failed');
    Mail::assertNotSent(ManualStockOrderCompletedMail::class);
    Mail::assertSent(ManualStockOrderAttentionMail::class, 1);

    $completed = $service->deductOutstanding($partial->fresh(), $this->user->id, false, null);

    expect($completed->status)->toBe('completed');
    Mail::assertSent(ManualStockOrderCompletedMail::class, 1);
});

it('keeps a completed deduction when the completion email cannot be delivered and retries only the email', function (): void {
    Mail::extend('manual-order-fail', fn () => new ManualOrderFailingTransport);
    config([
        'mail.default' => 'manual-order-fail',
        'mail.mailers.manual-order-fail' => ['transport' => 'manual-order-fail'],
    ]);
    $product = manualStockProduct(manualStockImport('notify-mail-fail'), 'Mail Fail Bracelet', 'MAIL11', 1411);
    $shopify = Mockery::mock(ShopifyInventoryAdjustmentService::class);
    $shopify->shouldReceive('currentQuantities')->andReturn(manualStockLevels(4, 4));
    $shopify->shouldReceive('decreaseOnHand')->once()->andReturn(['createdAt' => 'now']);
    $service = new ManualStockTransactionService($shopify);
    $result = $service->process($service->prepare(manualStockLive($product, 1)));

    expect($result->status)->toBe('completed')
        ->and($result->inventory_update_status)->toBe('completed')
        ->and($result->completion_notified_at)->toBeNull()
        ->and($result->completion_notification_error)->toContain('smtp down')
        ->and($result->impacts->where('status', 'completed'))->toHaveCount(1);

    Mail::fake();
    $sent = app(ManualStockOrderNotifier::class)->sendIfCompleted($result->fresh());

    expect($sent)->toBeTrue()
        ->and($result->fresh()->status)->toBe('completed')
        ->and($result->fresh()->completion_notified_at)->not->toBeNull()
        ->and($result->fresh()->completion_notification_error)->toBeNull();
    Mail::assertSentCount(1);
});

final class ManualOrderFailingTransport extends AbstractTransport
{
    protected function doSend(SentMessage $message): void
    {
        throw new RuntimeException('smtp down');
    }

    public function __toString(): string
    {
        return 'manual-order-fail';
    }
}
