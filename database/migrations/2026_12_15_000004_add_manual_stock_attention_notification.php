<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manual_stock_transactions', function (Blueprint $table): void {
            $table->timestamp('attention_notified_at')->nullable();
            $table->string('attention_notification_fingerprint')->nullable();
        });
        Schema::table('manual_stock_transaction_impacts', function (Blueprint $table): void {
            $table->timestamp('mutation_attempted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('manual_stock_transactions', function (Blueprint $table): void {
            $table->dropColumn(['attention_notified_at', 'attention_notification_fingerprint']);
        });
        Schema::table('manual_stock_transaction_impacts', function (Blueprint $table): void {
            $table->dropColumn('mutation_attempted_at');
        });
    }
};
