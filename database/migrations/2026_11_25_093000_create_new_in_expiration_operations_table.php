<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('new_in_expiration_operations')) {
            $this->reconcileExistingTable();

            return;
        }

        Schema::create('new_in_expiration_operations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('product_gid')->index();
            $table->string('active_product_gid')->nullable()->unique();
            $table->string('status', 32)->index();
            $table->json('tags_to_remove');
            $table->json('before_tags')->nullable();
            $table->timestamp('shopify_created_at')->nullable();
            $table->string('shopify_created_at_raw')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable()->index();
            $table->timestamp('mutating_at')->nullable();
            $table->timestamp('remote_confirmed_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['status', 'available_at']);
        });
    }

    private function reconcileExistingTable(): void
    {
        $tableName = 'new_in_expiration_operations';
        $columns = [
            'id', 'product_gid', 'active_product_gid', 'status', 'tags_to_remove',
            'before_tags', 'shopify_created_at', 'shopify_created_at_raw', 'attempts',
            'available_at', 'mutating_at', 'remote_confirmed_at', 'confirmed_at',
            'last_error', 'meta', 'created_at', 'updated_at',
        ];

        if (! Schema::hasColumns($tableName, $columns) || ! Schema::hasIndex($tableName, ['id'], 'primary')) {
            throw new RuntimeException("The existing {$tableName} table is missing required columns or its primary key.");
        }

        if (! Schema::hasIndex($tableName, ['active_product_gid'], 'unique')) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->unique('active_product_gid');
            });
        }

        foreach ([['product_gid'], ['status'], ['available_at'], ['status', 'available_at']] as $indexColumns) {
            if (! Schema::hasIndex($tableName, $indexColumns)) {
                Schema::table($tableName, function (Blueprint $table) use ($indexColumns): void {
                    $table->index($indexColumns);
                });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('new_in_expiration_operations');
    }
};
