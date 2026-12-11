<?php

use App\Services\TagNormalizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('new_product_drafts', 'additional_tags')) {
            return;
        }

        DB::table('new_product_drafts')
            ->whereNotNull('additional_tags')
            ->orderBy('id')
            ->select(['id', 'tags', 'additional_tags'])
            ->chunkById(100, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('new_product_drafts')->where('id', $row->id)->update([
                        'tags' => TagNormalizer::normalizeFromArray([
                            ...TagNormalizer::parseTokens(is_string($row->tags) ? $row->tags : null),
                            ...TagNormalizer::parseTokens(is_string($row->additional_tags) ? $row->additional_tags : null),
                        ]),
                    ]);
                }
            });

        Schema::table('new_product_drafts', function (Blueprint $table): void {
            $table->dropColumn('additional_tags');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('new_product_drafts', 'additional_tags')) {
            return;
        }

        Schema::table('new_product_drafts', function (Blueprint $table): void {
            $table->longText('additional_tags')->nullable()->after('tags');
        });
    }
};
