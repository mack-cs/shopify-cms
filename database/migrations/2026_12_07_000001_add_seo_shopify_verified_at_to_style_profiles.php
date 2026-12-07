<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('style_profiles', function (Blueprint $table): void {
            $table->timestamp('seo_shopify_verified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('style_profiles', function (Blueprint $table): void {
            $table->dropColumn('seo_shopify_verified_at');
        });
    }
};
