<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manual_stock_transactions', function (Blueprint $table): void {
            $table->boolean('inventory_override_authorised')->default(false);
            $table->unsignedBigInteger('inventory_override_authorised_by')->nullable();
            $table->foreign('inventory_override_authorised_by', 'mst_override_user_fk')->references('id')->on('users')->nullOnDelete();
            $table->timestamp('inventory_override_authorised_at')->nullable();
            $table->string('inventory_override_fingerprint', 64)->nullable();
            $table->json('inventory_override_snapshot')->nullable();
        });

        Schema::table('manual_stock_transaction_impacts', function (Blueprint $table): void {
            $table->integer('expected_available_after')->nullable();
            $table->integer('expected_on_hand_after')->nullable();
            $table->boolean('override_authorised')->default(false);
            $table->unsignedBigInteger('override_authorised_by')->nullable();
            $table->foreign('override_authorised_by', 'mst_impact_override_user_fk')->references('id')->on('users')->nullOnDelete();
            $table->timestamp('override_authorised_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('manual_stock_transaction_impacts', function (Blueprint $table): void {
            $table->dropForeign('mst_impact_override_user_fk');
            $table->dropColumn(['expected_available_after', 'expected_on_hand_after', 'override_authorised', 'override_authorised_by', 'override_authorised_at']);
        });

        Schema::table('manual_stock_transactions', function (Blueprint $table): void {
            $table->dropForeign('mst_override_user_fk');
            $table->dropColumn(['inventory_override_authorised', 'inventory_override_authorised_by', 'inventory_override_authorised_at', 'inventory_override_fingerprint', 'inventory_override_snapshot']);
        });
    }
};
