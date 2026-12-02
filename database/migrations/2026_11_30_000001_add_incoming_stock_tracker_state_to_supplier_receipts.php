<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('procurement_supplier_receipts', function (Blueprint $table): void {
            $table->string('incoming_tracker_status', 20)->nullable();
            $table->text('incoming_tracker_error')->nullable();
            $table->timestamp('incoming_tracker_synced_at')->nullable();
            $table->unsignedInteger('incoming_tracker_attempts')->default(0);
            $table->index(['incoming_tracker_status', 'id'], 'supplier_receipts_tracker_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('procurement_supplier_receipts', function (Blueprint $table): void {
            $table->dropIndex('supplier_receipts_tracker_status_idx');
            $table->dropColumn([
                'incoming_tracker_status', 'incoming_tracker_error',
                'incoming_tracker_synced_at', 'incoming_tracker_attempts',
            ]);
        });
    }
};
