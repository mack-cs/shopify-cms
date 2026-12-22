<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['new_product_drafts', 'products'] as $tableName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'additional_tags')) {
                continue;
            }

            DB::table($tableName)
                ->whereNotNull('additional_tags')
                ->orderBy('id')
                ->select(['id', 'additional_tags'])
                ->chunkById(200, function ($rows) use ($tableName): void {
                    foreach ($rows as $row) {
                        $kept = [];
                        foreach (preg_split('/[,;]/', (string) $row->additional_tags) ?: [] as $tag) {
                            $tag = trim((string) $tag);
                            if ($tag === '' || str_ends_with(strtolower($tag), '-sibling')) {
                                continue;
                            }
                            $kept[strtolower($tag)] = $tag;
                        }
                        DB::table($tableName)->where('id', $row->id)->update([
                            'additional_tags' => $kept === [] ? null : implode(', ', array_values($kept)),
                        ]);
                    }
                });
        }
    }

    public function down(): void
    {
        // Sibling tags remain on the product tag list; they are not restored into additional_tags.
    }
};
