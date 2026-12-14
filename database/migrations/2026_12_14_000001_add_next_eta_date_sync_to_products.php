<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            if (! Schema::hasColumn('products', 'next_eta_date')) {
                $table->date('next_eta_date')->nullable();
            }
            if (! Schema::hasColumn('products', 'next_eta_date_sync_status')) {
                $table->string('next_eta_date_sync_status', 32)->nullable()->index();
            }
            if (! Schema::hasColumn('products', 'next_eta_date_synced_value')) {
                $table->date('next_eta_date_synced_value')->nullable();
            }
            if (! Schema::hasColumn('products', 'next_eta_date_synced_at')) {
                $table->timestamp('next_eta_date_synced_at')->nullable();
            }
            if (! Schema::hasColumn('products', 'next_eta_date_sync_error')) {
                $table->text('next_eta_date_sync_error')->nullable();
            }
            if (! Schema::hasColumn('products', 'next_eta_date_desired_version')) {
                $table->unsignedBigInteger('next_eta_date_desired_version')->default(0);
            }
            if (! Schema::hasColumn('products', 'next_eta_date_source_changed_at')) {
                $table->timestamp('next_eta_date_source_changed_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $columns = [
                'next_eta_date',
                'next_eta_date_sync_status',
                'next_eta_date_synced_value',
                'next_eta_date_synced_at',
                'next_eta_date_sync_error',
                'next_eta_date_desired_version',
                'next_eta_date_source_changed_at',
            ];
            $existing = array_values(array_filter(
                $columns,
                fn (string $column): bool => Schema::hasColumn('products', $column)
            ));
            if ($existing !== []) {
                $table->dropColumn($existing);
            }
        });
    }
};
