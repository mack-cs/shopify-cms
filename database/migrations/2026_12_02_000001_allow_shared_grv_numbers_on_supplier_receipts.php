<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tableName = 'procurement_supplier_receipts';

        foreach (Schema::getIndexes($tableName) as $index) {
            if ($index['columns'] !== ['grv_number'] || $index['primary']) {
                continue;
            }

            if ($index['unique']) {
                Schema::table($tableName, function (Blueprint $table) use ($index): void {
                    $table->dropUnique($index['name']);
                });
            }
        }

        if (! Schema::hasIndex($tableName, ['grv_number'])) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->index('grv_number');
            });
        }
    }

    public function down(): void
    {
        // The original schema already allowed multiple receipt rows per GRV.
    }
};
