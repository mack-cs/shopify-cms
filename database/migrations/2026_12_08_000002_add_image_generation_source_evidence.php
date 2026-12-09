<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shopify_image_import_batches', function (Blueprint $table): void {
            $table->boolean('originals_for_generation')->default(false);
        });
        Schema::table('shopify_image_import_items', function (Blueprint $table): void {
            $table->unsignedBigInteger('original_image_id')->nullable()->index();
            $table->json('original_evidence')->nullable();
        });
        Schema::create('image_generation_designations', function (Blueprint $table): void {
            $table->unsignedBigInteger('image_id')->primary();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('role', 20);
            $table->boolean('selected')->default(false);
            $table->json('evidence');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Retain verified image source evidence during application rollback.');
    }
};
