<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('external_agent_lifestyle_submissions')) {
            Schema::create('external_agent_lifestyle_submissions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('product_id')->constrained('products');
                $table->string('agent', 100);
                $table->string('idempotency_key', 255);
                $table->char('content_sha256', 64);
                $table->text('alt_text');
                $table->unsignedInteger('lifestyle_image_position');
                $table->string('status', 32)->default('pending');
                $table->foreignId('image_asset_id')->nullable()->constrained('image_assets');
                $table->foreignId('image_id')->nullable()->constrained('images')->nullOnDelete();
                $table->unsignedInteger('width_px');
                $table->unsignedInteger('height_px');
                $table->unsignedBigInteger('byte_size');
                $table->string('mime_type', 100);
                $table->string('sync_status', 32)->default('awaiting_approval');
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->timestamps();

                $table->unique(['agent', 'idempotency_key'], 'eals_agent_idempotency_unique');
                $table->index(['product_id', 'status'], 'eals_product_status_idx');
            });

            return;
        }

        Schema::table('external_agent_lifestyle_submissions', function (Blueprint $table): void {
            $indexes = collect(Schema::getIndexes('external_agent_lifestyle_submissions'))->pluck('name');
            if (! $indexes->contains('eals_agent_idempotency_unique')) {
                $table->unique(['agent', 'idempotency_key'], 'eals_agent_idempotency_unique');
            }
            if (! $indexes->contains('eals_product_status_idx')) {
                $table->index(['product_id', 'status'], 'eals_product_status_idx');
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('external_agent_lifestyle_submissions');
    }
};
