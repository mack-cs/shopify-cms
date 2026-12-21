<?php

use App\Jobs\RunProcurementPipelineJob;
use App\Models\Import;
use App\Models\ProcurementPrediction;
use App\Models\ProcurementPredictionInput;
use App\Models\ProcurementPredictionRun;
use App\Models\Product;
use App\Models\ProductMovementReportRow;
use App\Models\ProductMovementReportRun;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $db = DB::connection();
    if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
        throw new RuntimeException('External agent API tests require in-memory SQLite.');
    }
    config([
        'external_agent.token_hashes' => [
            'test-agent' => hash('sha256', 'fixture-agent-token'),
            'other-agent' => hash('sha256', 'other-agent-token'),
        ],
        'external_agent.stock_prediction_readers' => ['test-agent'],
        'external_agent.procurement_readers' => [],
    ]);
    Http::fake();
    Bus::fake();
    $this->predictionLogs = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event): void {
        $this->predictionLogs[] = $event;
    });
    $this->travelTo('2026-08-26 09:00:00');
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    $this->withToken('fixture-agent-token');
    $this->predictionImport = Import::create([
        'created_by' => User::factory()->create()->id,
        'filename' => 'stock-prediction-api.csv',
        'mode' => 'overwrite',
        'status' => 'ready',
    ]);
});

it('requires the external agent credential and the stock prediction read permission', function (): void {
    $this->flushHeaders()->getJson('/api/v1/stock-predictions')->assertUnauthorized();
    $this->withToken('other-agent-token')->getJson('/api/v1/stock-predictions')->assertForbidden()
        ->assertJsonPath('message', 'This external agent cannot read stock predictions.');
    config(['external_agent.stock_prediction_readers' => []]);
    $this->withToken('fixture-agent-token')->getJson('/api/v1/stock-predictions')->assertForbidden();
    config(['external_agent.stock_prediction_readers' => ['test-agent']]);
    stockPredictionFixture($this->predictionImport);
    $this->getJson('/api/v1/stock-predictions')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    expect(collect($this->predictionLogs)->contains(fn (MessageLogged $event): bool => $event->message === 'External agent stock prediction read.'
        && ($event->context['agent'] ?? null) === 'other-agent'
        && ($event->context['status'] ?? null) === 403))->toBeTrue();
});

it('returns the latest completed prediction and a selected historical date', function (): void {
    $fixture = stockPredictionFixture($this->predictionImport);
    stockPredictionRun($this->predictionImport, '2026-08-25', 'failed', 'LAB0148', [
        'predicted_weekly_demand' => 9,
        'action_status' => 'ORDER_NOW',
    ]);

    $this->getJson('/api/v1/stock-predictions')
        ->assertOk()
        ->assertJsonPath('data.0.sku', 'LAB0148')
        ->assertJsonPath('data.0.calculation_date', '2026-08-18')
        ->assertJsonPath('data.0.predicted_weekly_demand', '1.8159')
        ->assertJsonPath('data.0.generated_at', '2026-08-17T18:11:50+02:00');

    $this->getJson('/api/v1/stock-predictions?calculation_date=2026-08-12')
        ->assertOk()
        ->assertJsonPath('data.0.calculation_date', '2026-08-12')
        ->assertJsonPath('data.0.predicted_weekly_demand', '1.2700')
        ->assertJsonPath('data.0.generated_at', '2026-08-12T19:57:13+02:00');

    $this->getJson('/api/v1/stock-predictions?calculation_date=2026-08-25')
        ->assertNotFound()
        ->assertJsonPath('message', 'No completed stock prediction is available for that date.');

    expect($fixture['latest']->status)->toBe(ProcurementPredictionRun::STATUS_COMPLETED);
});

it('returns stored prediction outputs and omits internal model fields', function (): void {
    stockPredictionFixture($this->predictionImport);

    $row = $this->getJson('/api/v1/stock-predictions?sku=lab0148')->assertOk()->json('data.0');
    expect($row)->toMatchArray([
        'sku' => 'LAB0148',
        'product_name' => 'Corona Sunsets Bracelet',
        'current_inventory' => 0,
        'average_weekly_demand' => '1.5000',
        'predicted_weekly_demand' => '1.8159',
        'estimated_days_of_stock_remaining' => '0.00',
        'predicted_runout_date' => '2026-08-17',
        'recommended_order_by_date' => null,
        'stock_required_for_attention_horizon' => 9,
        'stock_required_for_lead_time' => 24,
        'preliminary_order_quantity' => 25,
        'quantity_on_order' => 4,
        'projected_inventory_position' => 4,
        'recommended_order_before_incoming_stock' => 25,
        'additional_order_required' => 21,
        'incoming_stock_covers_requirement' => false,
        'stockout_before_incoming_arrival' => true,
        'procurement_actioned' => true,
        'ignore' => false,
        'action_status' => 'ORDER_NOW',
        'action_reason' => 'Stock does not cover lead time.',
        'data_quality_status' => 'OK',
        'data_quality_warning' => null,
    ]);
    expect($row)->not->toHaveKeys([
        'model_version', 'selected_model_information', 'metadata', 'ml_predicted_weekly_demand',
        'weighted_predicted_weekly_demand', 'selected_prediction_method', 'manager_note',
        'source_sheet', 'quantity_on_order_phase_1', 'eta_date_phase_1',
    ]);
});

it('returns the linked movement and incoming stock snapshots', function (): void {
    stockPredictionFixture($this->predictionImport);

    $response = $this->getJson('/api/v1/stock-predictions/inputs?sku=LAB0148&per_page=1')->assertOk()
        ->assertJsonPath('calculation_date', '2026-08-18')
        ->assertJsonPath('movement_snapshot_available', true)
        ->assertJsonPath('incoming_stock_snapshot_available', true)
        ->assertJsonPath('data.0.movement.net_units_sold', 11)
        ->assertJsonPath('data.0.movement.direct_net_units_sold', 8)
        ->assertJsonPath('data.0.movement.stack_attributed_net_units', 3)
        ->assertJsonPath('data.0.movement.analysis_end_date', '2026-08-18')
        ->assertJsonPath('data.0.movement.current_inventory', 0)
        ->assertJsonPath('data.0.incoming_stock.total_quantity_on_order', 4)
        ->assertJsonPath('data.0.incoming_stock.ignore', false)
        ->assertJsonPath('data.0.incoming_stock.procurement_actioned', true)
        ->assertJsonPath('data.0.incoming_stock.snapshot_at', '2026-08-17T18:11:25+02:00');

    expect($response->json('data.0.movement.contributing_stack_skus'))->toBe(['STACK1'])
        ->and($response->json('data.0.incoming_stock'))->not->toHaveKeys(['source_sheet', 'quantity_on_order_phase_1', 'eta_date_phase_1'])
        ->and($response->json('data.0.movement'))->not->toHaveKey('settings');

    $this->getJson('/api/v1/stock-predictions/inputs?calculation_date=2026-08-12&sku=LAB0148')
        ->assertOk()
        ->assertJsonPath('data.0.movement.net_units_sold', 6)
        ->assertJsonPath('data.0.movement.analysis_end_date', '2026-08-12')
        ->assertJsonPath('incoming_stock_snapshot_available', false)
        ->assertJsonPath('data.0.incoming_stock_available', false)
        ->assertJsonPath('data.0.incoming_stock', null);
});

it('returns retained inputs and outputs for one sku', function (): void {
    stockPredictionFixture($this->predictionImport);

    $this->getJson('/api/v1/stock-predictions/lab0148?calculation_date=2026-08-18')
        ->assertOk()
        ->assertJsonPath('data.0.sku', 'LAB0148')
        ->assertJsonPath('data.0.output.predicted_weekly_demand', '1.8159')
        ->assertJsonPath('data.0.movement.net_units_sold', 11)
        ->assertJsonPath('data.0.incoming_stock.total_quantity_on_order', 4)
        ->assertJsonPath('data.0.output_available', true)
        ->assertJsonPath('data.0.incoming_stock_available', true);

    $this->getJson('/api/v1/stock-predictions/MISSING')->assertNotFound()
        ->assertJsonPath('message', 'SKU not found.');
});

it('filters and paginates prediction outputs', function (): void {
    stockPredictionFixture($this->predictionImport);

    $this->getJson('/api/v1/stock-predictions?per_page=1')
        ->assertOk()
        ->assertJsonPath('per_page', 1)
        ->assertJsonPath('current_page', 1)
        ->assertJsonCount(1, 'data');
    expect($this->getJson('/api/v1/stock-predictions?per_page=1')->json('next_page_url'))->not->toBeNull();

    $this->getJson('/api/v1/stock-predictions?action_status=no_action&vendor=leigh%20avenue')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.sku', 'LRB0015');
    $this->getJson('/api/v1/stock-predictions?generated_from=2026-08-17&generated_to=2026-08-17')
        ->assertOk()
        ->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/stock-predictions?per_page=101')->assertUnprocessable();
    $this->getJson('/api/v1/stock-predictions?calculation_date=18-08-2026')->assertUnprocessable();
});

it('does not change prediction records or start a prediction run', function (): void {
    $fixture = stockPredictionFixture($this->predictionImport);
    $before = [
        'runs' => ProcurementPredictionRun::query()->count(),
        'predictions' => ProcurementPrediction::query()->count(),
        'inputs' => ProcurementPredictionInput::query()->count(),
        'movement' => ProductMovementReportRow::query()->count(),
        'demand' => $fixture['latestPrediction']->predicted_weekly_demand,
        'quantity' => $fixture['input']->total_quantity_on_order,
    ];

    $this->getJson('/api/v1/stock-predictions')->assertOk();
    $this->getJson('/api/v1/stock-predictions/inputs')->assertOk();
    $this->getJson('/api/v1/stock-predictions/LAB0148')->assertOk();
    $this->postJson('/api/v1/stock-predictions')->assertStatus(405);
    $this->patchJson('/api/v1/stock-predictions/LAB0148')->assertStatus(405);
    $this->deleteJson('/api/v1/stock-predictions/inputs')->assertStatus(405);

    expect(ProcurementPredictionRun::query()->count())->toBe($before['runs'])
        ->and(ProcurementPrediction::query()->count())->toBe($before['predictions'])
        ->and(ProcurementPredictionInput::query()->count())->toBe($before['inputs'])
        ->and(ProductMovementReportRow::query()->count())->toBe($before['movement'])
        ->and($fixture['latestPrediction']->fresh()->predicted_weekly_demand)->toBe($before['demand'])
        ->and($fixture['input']->fresh()->total_quantity_on_order)->toBe($before['quantity']);
    Http::assertNothingSent();
    Bus::assertNotDispatched(RunProcurementPipelineJob::class);
    expect(collect($this->predictionLogs)->contains(fn (MessageLogged $event): bool => $event->message === 'External agent stock prediction read.'
        && ($event->context['agent'] ?? null) === 'test-agent'
        && ($event->context['path'] ?? null) === '/api/v1/stock-predictions'
        && ($event->context['status'] ?? null) === 200))->toBeTrue();
    expect(collect($this->predictionLogs)->flatMap(fn (MessageLogged $event): array => $event->context)->contains('fixture-agent-token'))->toBeFalse();
});

/**
 * @return array{latest: ProcurementPredictionRun, latestPrediction: ProcurementPrediction, input: ProcurementPredictionInput}
 */
function stockPredictionFixture(Import $import): array
{
    $historical = stockPredictionRun($import, '2026-08-12', 'completed', 'LAB0148', [
        'predicted_weekly_demand' => 1.27,
        'generated_at' => '2026-08-12 19:57:13',
        'net_units_sold' => 6,
    ], incoming: false);
    $latest = stockPredictionRun($import, '2026-08-18', 'completed', 'LAB0148', [
        'predicted_weekly_demand' => 1.8159,
        'generated_at' => '2026-08-17 18:11:50',
        'net_units_sold' => 11,
        'quantity_on_order' => 4,
    ], incoming: true);
    stockPredictionExtra($latest['run'], $import, 'LRB0015', 'NO_ACTION', 'Leigh Avenue');

    return [
        'latest' => $latest['run'],
        'latestPrediction' => $latest['prediction'],
        'input' => $latest['input'],
        'historical' => $historical['run'],
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array{run: ProcurementPredictionRun, prediction: ProcurementPrediction, input: ?ProcurementPredictionInput}
 */
function stockPredictionRun(Import $import, string $date, string $status, string $sku, array $overrides, bool $incoming = true): array
{
    $movement = ProductMovementReportRun::query()->create([
        'calculation_date' => $date,
        'analysis_start_date' => CarbonDate($date, 6),
        'analysis_end_date' => $date,
        'months_analysed' => 6,
        'status' => ProductMovementReportRun::STATUS_COMPLETED,
        'row_count' => 1,
        'completed_at' => $date.' 06:00:00',
        'source_version' => 'product-movement-v2',
        'settings' => ['internal' => true],
    ]);
    $run = ProcurementPredictionRun::query()->create([
        'run_uuid' => (string) Str::uuid(),
        'calculation_date' => $date,
        'status' => $status,
        'product_movement_report_run_id' => $movement->id,
        'default_lead_time_days' => 56,
        'attention_horizon_days' => 21,
        'model_version' => 'hidden-model',
        'selected_model_information' => ['hidden' => true],
        'metadata' => ['hidden' => true],
        'started_at' => $date.' 06:30:00',
        'completed_at' => $status === 'completed' ? ($overrides['generated_at'] ?? $date.' 07:00:00') : $date.' 07:15:00',
        'incoming_stock_snapshot_at' => $incoming ? '2026-08-17 18:11:25' : null,
    ]);
    $product = Product::withoutEvents(fn () => Product::create([
        'import_id' => $import->id,
        'shopify_id' => 'gid://shopify/Product/'.$sku.$date,
        'status' => 'active',
        'title' => 'Corona Sunsets Bracelet',
        'handle' => strtolower($sku).'-'.$date,
        'vendor' => 'Corona',
    ]));
    $variant = Variant::withoutEvents(fn () => Variant::create([
        'product_id' => $product->id,
        'sku' => $sku,
        'shopify_id' => 'gid://shopify/ProductVariant/'.$sku.$date,
        'current_available_quantity' => 0,
    ]));
    ProductMovementReportRow::query()->create([
        'product_movement_report_run_id' => $movement->id,
        'product_id' => $product->id,
        'variant_id' => $variant->id,
        'shopify_product_id' => $product->shopify_id,
        'shopify_variant_id' => $variant->shopify_id,
        'product_title' => $product->title,
        'variant_title' => 'Default',
        'sku' => $sku,
        'vendor' => 'Corona',
        'product_type' => 'Bracelet',
        'product_status' => 'active',
        'movement_product_kind' => 'standard',
        'analysis_start_date' => $movement->analysis_start_date,
        'analysis_end_date' => $date,
        'months_analysed' => 6,
        'gross_units_sold' => ((int) ($overrides['net_units_sold'] ?? 11)) + 1,
        'refunded_units' => 1,
        'net_units_sold' => $overrides['net_units_sold'] ?? 11,
        'direct_gross_units_sold' => 9,
        'direct_refunded_units' => 1,
        'direct_net_units_sold' => 8,
        'stack_attributed_gross_units' => 3,
        'stack_attributed_refunded_units' => 0,
        'stack_attributed_net_units' => 3,
        'contributing_stack_skus' => ['STACK1'],
        'order_count' => 7,
        'average_units_per_month' => 2,
        'average_units_per_30_days' => 2,
        'months_with_sales' => 4,
        'sales_consistency_percentage' => 66.5,
        'movement_score' => 70,
        'movement_classification' => 'medium_moving',
        'recommended_action' => 'review',
        'inventory_tracked' => true,
        'current_inventory' => 0,
        'current_inventory_status' => 'out_of_stock',
        'currently_on_sale' => false,
        'current_price' => 450,
        'compare_at_price' => 500,
        'discount_percentage' => 10,
        'data_quality_note' => null,
    ]);
    $prediction = ProcurementPrediction::query()->create([
        'procurement_prediction_run_id' => $run->id,
        'shopify_product_id' => $product->shopify_id,
        'shopify_variant_id' => $variant->shopify_id,
        'sku' => $sku,
        'product_name' => $product->title,
        'variant_name' => 'Default',
        'vendor' => 'Corona',
        'product_type' => 'Bracelet',
        'average_weekly_demand' => 1.5,
        'predicted_weekly_demand' => $overrides['predicted_weekly_demand'] ?? 1.8159,
        'ml_predicted_weekly_demand' => 9.9,
        'weighted_predicted_weekly_demand' => 8.8,
        'selected_prediction_method' => 'hidden-method',
        'current_inventory' => 0,
        'ignore' => false,
        'attention_horizon_days' => 21,
        'lead_time_days_used' => 56,
        'lead_time_source' => 'GLOBAL_DEFAULT',
        'estimated_days_of_stock_remaining' => 0,
        'predicted_runout_date' => '2026-08-17',
        'recommended_order_by_date' => null,
        'stock_required_for_attention_horizon' => 9,
        'stock_required_for_lead_time' => 24,
        'preliminary_order_quantity' => 25,
        'total_quantity_on_order' => $overrides['quantity_on_order'] ?? 0,
        'projected_inventory_position' => $overrides['quantity_on_order'] ?? 0,
        'recommended_order_before_incoming_stock' => 25,
        'additional_order_required' => 21,
        'incoming_stock_covers_requirement' => false,
        'stockout_before_incoming_arrival' => true,
        'procurement_actioned' => ($overrides['quantity_on_order'] ?? 0) > 0,
        'action_status' => $overrides['action_status'] ?? 'ORDER_NOW',
        'action_reason' => 'Stock does not cover lead time.',
        'data_quality_status' => 'OK',
        'manager_note' => 'internal note',
        'generated_at' => $overrides['generated_at'] ?? $date.' 07:00:00',
    ]);
    $input = null;
    if ($incoming) {
        $input = ProcurementPredictionInput::query()->create([
            'procurement_prediction_run_id' => $run->id,
            'variant_id' => $variant->id,
            'shopify_product_id' => $product->shopify_id,
            'shopify_variant_id' => $variant->shopify_id,
            'sku' => $sku,
            'ignore' => false,
            'total_quantity_on_order' => $overrides['quantity_on_order'] ?? 0,
            'procurement_actioned' => ($overrides['quantity_on_order'] ?? 0) > 0,
            'source_sheet' => 'google_sheets:hidden',
            'source_changed_at' => '2026-08-13 21:16:15',
            'quantity_on_order_phase_1' => 4,
            'eta_date_phase_1' => '2026-09-01',
        ]);
    }

    return ['run' => $run, 'prediction' => $prediction, 'input' => $input];
}

function stockPredictionExtra(ProcurementPredictionRun $run, Import $import, string $sku, string $status, string $vendor): void
{
    $product = Product::withoutEvents(fn () => Product::create([
        'import_id' => $import->id,
        'shopify_id' => 'gid://shopify/Product/'.$sku,
        'status' => 'active',
        'title' => 'Gold Bracelet',
        'handle' => strtolower($sku),
        'vendor' => $vendor,
    ]));
    $variant = Variant::withoutEvents(fn () => Variant::create([
        'product_id' => $product->id,
        'sku' => $sku,
        'shopify_id' => 'gid://shopify/ProductVariant/'.$sku,
        'current_available_quantity' => 8,
    ]));
    ProductMovementReportRow::query()->create([
        'product_movement_report_run_id' => $run->product_movement_report_run_id,
        'product_id' => $product->id,
        'variant_id' => $variant->id,
        'shopify_product_id' => $product->shopify_id,
        'shopify_variant_id' => $variant->shopify_id,
        'product_title' => $product->title,
        'sku' => $sku,
        'vendor' => $vendor,
        'product_type' => 'Bracelet',
        'movement_product_kind' => 'standard',
        'analysis_start_date' => '2026-02-19',
        'analysis_end_date' => '2026-08-18',
        'months_analysed' => 6,
        'net_units_sold' => 2,
        'movement_classification' => 'slow_moving',
        'current_inventory' => 8,
    ]);
    ProcurementPrediction::query()->create([
        'procurement_prediction_run_id' => $run->id,
        'shopify_product_id' => $product->shopify_id,
        'shopify_variant_id' => $variant->shopify_id,
        'sku' => $sku,
        'product_name' => $product->title,
        'vendor' => $vendor,
        'predicted_weekly_demand' => 0.4,
        'current_inventory' => 8,
        'ignore' => false,
        'attention_horizon_days' => 21,
        'lead_time_days_used' => 56,
        'lead_time_source' => 'GLOBAL_DEFAULT',
        'action_status' => $status,
        'generated_at' => '2026-08-17 18:11:50',
    ]);
}

function CarbonDate(string $end, int $months): string
{
    return \Illuminate\Support\Carbon::parse($end)->subMonthsNoOverflow($months)->addDay()->toDateString();
}
