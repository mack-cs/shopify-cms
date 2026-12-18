<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('procurement_eta_report_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->string('period_key', 16)->unique();
            $table->string('status', 32);
            $table->string('primary_recipient')->nullable();
            $table->json('cc_recipients')->nullable();
            $table->unsignedInteger('overdue_lines')->default(0);
            $table->unsignedInteger('due_today_lines')->default(0);
            $table->unsignedInteger('upcoming_lines')->default(0);
            $table->text('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });

        Schema::table('procurement_supplier_order_lines', function (Blueprint $table): void {
            $table->index(['status', 'eta_date'], 'proc_sup_lines_status_eta_ix');
        });
    }

    public function down(): void
    {
        Schema::table('procurement_supplier_order_lines', function (Blueprint $table): void {
            $table->dropIndex('proc_sup_lines_status_eta_ix');
        });
        Schema::dropIfExists('procurement_eta_report_deliveries');
        if (Schema::hasColumn('users', 'is_service_account')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('is_service_account');
            });
        }
    }
};
