<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('external_agent_lifestyle_submissions', function (Blueprint $table): void {
            if (! Schema::hasColumn('external_agent_lifestyle_submissions', 'placement_mode')) {
                $table->string('placement_mode', 32)->default('draft_lip')->after('lifestyle_image_position');
            }
            if (! Schema::hasColumn('external_agent_lifestyle_submissions', 'operation')) {
                $table->string('operation', 16)->default('insert')->after('placement_mode');
            }
            if (! Schema::hasColumn('external_agent_lifestyle_submissions', 'image_type')) {
                $table->string('image_type', 32)->nullable()->after('operation');
            }
            if (! Schema::hasColumn('external_agent_lifestyle_submissions', 'target_image_id')) {
                $table->foreignId('target_image_id')->nullable()->after('image_id')->constrained('images')->nullOnDelete();
            }
            if (! Schema::hasColumn('external_agent_lifestyle_submissions', 'target_photograph_version')) {
                $table->unsignedInteger('target_photograph_version')->nullable()->after('target_image_id');
            }
            if (! Schema::hasColumn('external_agent_lifestyle_submissions', 'target_image_asset_id')) {
                $table->unsignedBigInteger('target_image_asset_id')->nullable()->after('target_photograph_version');
            }
            if (! Schema::hasColumn('external_agent_lifestyle_submissions', 'target_position')) {
                $table->unsignedInteger('target_position')->nullable()->after('target_image_asset_id');
            }
        });

        if (! $this->foreignKeyExists('external_agent_lifestyle_submissions', 'target_image_asset_id')) {
            Schema::table('external_agent_lifestyle_submissions', function (Blueprint $table): void {
                $table->foreign('target_image_asset_id', 'eals_target_asset_fk')
                    ->references('id')
                    ->on('image_assets')
                    ->nullOnDelete();
            });
        }

        if (! Schema::hasTable('product_image_filename_reservations')) {
            Schema::create('product_image_filename_reservations', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->string('filename', 255);
                $table->timestamps();
                $table->unique(['product_id', 'filename'], 'product_image_filename_unique');
            });
        }

        $this->reserveExistingFilenames();
    }

    public function down(): void
    {
        Schema::dropIfExists('product_image_filename_reservations');

        Schema::table('external_agent_lifestyle_submissions', function (Blueprint $table): void {
            $columns = [
                'target_position',
                'target_image_asset_id',
                'target_photograph_version',
                'target_image_id',
                'image_type',
                'operation',
                'placement_mode',
            ];
            foreach ($columns as $column) {
                if (Schema::hasColumn('external_agent_lifestyle_submissions', $column)) {
                    if (in_array($column, ['target_image_id', 'target_image_asset_id'], true)) {
                        $table->dropConstrainedForeignId($column);
                    } else {
                        $table->dropColumn($column);
                    }
                }
            }
        });
    }

    private function foreignKeyExists(string $table, string $column): bool
    {
        return collect(Schema::getForeignKeys($table))
            ->contains(fn (array $key): bool => in_array($column, $key['columns'], true));
    }

    private function reserveExistingFilenames(): void
    {
        DB::table('images')->orderBy('id')->select([
            'id', 'product_id', 'approved_filename', 'last_shopify_synced_filename',
        ])->chunkById(500, function ($rows): void {
            $this->insertReservations($rows->flatMap(function (object $row): array {
                return $this->pairs((int) $row->product_id, [
                    $row->approved_filename ?? null,
                    $row->last_shopify_synced_filename ?? null,
                ]);
            })->all());
        });

        if (! Schema::hasTable('image_revisions')) {
            return;
        }

        DB::table('image_revisions')->orderBy('id')->select(['id', 'snapshot'])->chunkById(500, function ($rows): void {
            $pairs = [];
            foreach ($rows as $row) {
                $snapshot = json_decode((string) $row->snapshot, true);
                if (! is_array($snapshot)) {
                    continue;
                }
                foreach ($this->pairs((int) ($snapshot['product_id'] ?? 0), [
                    $snapshot['approved_filename'] ?? null,
                    $snapshot['last_shopify_synced_filename'] ?? null,
                ]) as $pair) {
                    $pairs[] = $pair;
                }
            }
            $this->insertReservations($pairs);
        });
    }

    /**
     * @param  list<string|null>  $filenames
     * @return list<array{product_id: int, filename: string}>
     */
    private function pairs(int $productId, array $filenames): array
    {
        if ($productId < 1) {
            return [];
        }
        $pairs = [];
        foreach ($filenames as $filename) {
            $name = trim((string) $filename);
            if ($name !== '') {
                $pairs[] = ['product_id' => $productId, 'filename' => $name];
            }
        }

        return $pairs;
    }

    /**
     * @param  list<array{product_id: int, filename: string}>  $pairs
     */
    private function insertReservations(array $pairs): void
    {
        $now = now();
        $unique = [];
        foreach ($pairs as $pair) {
            $unique[$pair['product_id'].'|'.$pair['filename']] = $pair + [
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if ($unique === []) {
            return;
        }
        foreach (array_chunk(array_values($unique), 200) as $chunk) {
            DB::table('product_image_filename_reservations')->insertOrIgnore($chunk);
        }
    }
};
