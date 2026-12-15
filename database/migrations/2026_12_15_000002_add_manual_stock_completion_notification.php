<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manual_stock_transactions', function (Blueprint $table): void {
            $table->timestamp('completion_notified_at')->nullable();
            $table->text('completion_notification_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('manual_stock_transactions', function (Blueprint $table): void {
            $table->dropColumn(['completion_notified_at', 'completion_notification_error']);
        });
    }
};
