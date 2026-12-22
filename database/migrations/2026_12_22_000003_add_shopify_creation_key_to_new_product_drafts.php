<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('new_product_drafts', function (Blueprint $table): void {
            if (! Schema::hasColumn('new_product_drafts', 'shopify_creation_key')) {
                $table->string('shopify_creation_key', 64)->nullable()->unique();
            }
        });
    }

    public function down(): void
    {
        Schema::table('new_product_drafts', function (Blueprint $table): void {
            if (Schema::hasColumn('new_product_drafts', 'shopify_creation_key')) {
                $table->dropUnique(['shopify_creation_key']);
                $table->dropColumn('shopify_creation_key');
            }
        });
    }
};
