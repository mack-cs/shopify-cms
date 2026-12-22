<?php

use App\Models\Tag;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<int, string> */
    private array $knownEngravingTags = [
        'chevron-engrave',
        'large-facets-engrave',
        'rectangle-engrave',
        'rounded-engrave',
        'rounded-squares-engrave',
        'slims-engrave',
        'square-medium-engrave',
    ];

    public function up(): void
    {
        foreach (['new_product_drafts', 'products'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                if (! Schema::hasColumn($tableName, 'additional_tags')) {
                    $table->longText('additional_tags')->nullable();
                }
                if (! Schema::hasColumn($tableName, 'engraved_options')) {
                    $table->longText('engraved_options')->nullable();
                }
            });
        }

        foreach ($this->knownEngravingTags as $tag) {
            Tag::query()->insertOrIgnore([
                'name' => $tag,
                'active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->backfillEngravedOptions('new_product_drafts');
        $this->backfillEngravedOptions('products');
        $this->backfillAdditionalTags('new_product_drafts');
        $this->backfillAdditionalTags('products');
    }

    public function down(): void
    {
        foreach (['new_product_drafts', 'products'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                $drop = [];
                if (Schema::hasColumn($tableName, 'additional_tags')) {
                    $drop[] = 'additional_tags';
                }
                if (Schema::hasColumn($tableName, 'engraved_options')) {
                    $drop[] = 'engraved_options';
                }
                if ($drop !== []) {
                    $table->dropColumn($drop);
                }
            });
        }
    }

    private function backfillEngravedOptions(string $tableName): void
    {
        if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'tags')) {
            return;
        }

        DB::table($tableName)
            ->whereNotNull('tags')
            ->orderBy('id')
            ->select(['id', 'tags'])
            ->chunkById(200, function ($rows) use ($tableName): void {
                foreach ($rows as $row) {
                    $engraved = [];
                    foreach (preg_split('/[,;]/', (string) $row->tags) ?: [] as $tag) {
                        $tag = trim((string) $tag);
                        if ($tag !== '' && str_ends_with(strtolower($tag), '-engrave')) {
                            $engraved[strtolower($tag)] = $tag;
                        }
                    }
                    if ($engraved === []) {
                        continue;
                    }
                    ksort($engraved, SORT_STRING);
                    DB::table($tableName)->where('id', $row->id)->update([
                        'engraved_options' => implode(', ', array_values($engraved)),
                    ]);
                }
            });
    }

    private function backfillAdditionalTags(string $tableName): void
    {
        if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'tags') || ! Schema::hasColumn($tableName, 'additional_tags')) {
            return;
        }

        $persistent = app(\App\Services\PersistentProductTags::class);

        DB::table($tableName)
            ->whereNotNull('tags')
            ->where(function ($query): void {
                $query->whereNull('additional_tags')->orWhere('additional_tags', '');
            })
            ->orderBy('id')
            ->select(['id', 'tags'])
            ->chunkById(200, function ($rows) use ($tableName, $persistent): void {
                foreach ($rows as $row) {
                    $unmanaged = $persistent->unmanagedTokens(
                        preg_split('/[,;]/', (string) $row->tags) ?: []
                    );
                    if ($unmanaged === []) {
                        continue;
                    }
                    DB::table($tableName)->where('id', $row->id)->update([
                        'additional_tags' => implode(', ', $unmanaged),
                    ]);
                }
            });
    }
};
