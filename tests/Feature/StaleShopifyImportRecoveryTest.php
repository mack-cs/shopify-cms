<?php

use App\Jobs\ShopifySyncJob;
use App\Models\Import;
use App\Models\User;
use App\Services\StaleShopifyImportRecovery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('marks an abandoned processing import failed when its sync job is no longer running', function (): void {
    $import = Import::query()->create([
        'filename' => 'shopify-api',
        'mode' => 'overwrite',
        'status' => 'processing',
        'created_by' => User::factory()->create()->id,
        'is_current' => true,
        'is_valid' => true,
    ]);
    $import->forceFill([
        'created_at' => now()->subHours(5),
        'updated_at' => now()->subHours(5),
    ])->save();

    DB::table('failed_jobs')->insert([
        'uuid' => 'abandoned-sync',
        'connection' => 'database',
        'queue' => 'default',
        'payload' => json_encode([
            'displayName' => ShopifySyncJob::class,
            'data' => ['command' => 'O:23:"App\\Jobs\\ShopifySyncJob":1:{s:33:"'."\0".'App\\Jobs\\ShopifySyncJob'."\0".'importId";i:'.$import->id.';}'],
        ]),
        'exception' => 'Illuminate\\Queue\\MaxAttemptsExceededException',
        'failed_at' => now()->subHours(4),
    ]);

    $recovered = app(StaleShopifyImportRecovery::class)->recoverAbandoned();

    expect($recovered)->toBe(1)
        ->and($import->fresh()->status)->toBe('failed');
});

it('does not reset a processing import while its sync job is still queued', function (): void {
    $import = Import::query()->create([
        'filename' => 'shopify-api',
        'mode' => 'overwrite',
        'status' => 'processing',
        'created_by' => User::factory()->create()->id,
        'is_current' => true,
        'is_valid' => true,
    ]);
    $import->forceFill([
        'created_at' => now()->subHours(5),
        'updated_at' => now()->subHours(5),
    ])->save();

    DB::table('jobs')->insert([
        'queue' => 'default',
        'payload' => json_encode([
            'displayName' => ShopifySyncJob::class,
            'data' => ['command' => 'O:23:"App\\Jobs\\ShopifySyncJob":1:{s:33:"'."\0".'App\\Jobs\\ShopifySyncJob'."\0".'importId";i:'.$import->id.';}'],
        ]),
        'attempts' => 0,
        'reserved_at' => time(),
        'available_at' => time(),
        'created_at' => time(),
    ]);

    $recovered = app(StaleShopifyImportRecovery::class)->recoverAbandoned();

    expect($recovered)->toBe(0)
        ->and($import->fresh()->status)->toBe('processing')
        ->and(app(StaleShopifyImportRecovery::class)->syncJobIsActive($import))->toBeTrue();
});

it('marks a processing import failed when the sync job fails', function (): void {
    $import = Import::query()->create([
        'filename' => 'shopify-api',
        'mode' => 'overwrite',
        'status' => 'processing',
        'created_by' => User::factory()->create()->id,
        'is_current' => true,
        'is_valid' => true,
    ]);

    (new ShopifySyncJob($import->id))->failed(new RuntimeException('worker stopped'));

    expect($import->fresh()->status)->toBe('failed');
});
