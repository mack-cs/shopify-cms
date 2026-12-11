<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('external_agent_lifestyle_submissions', function (Blueprint $table): void {
            if (! Schema::hasColumn('external_agent_lifestyle_submissions', 'target_role')) {
                $table->string('target_role', 32)->nullable()->after('target_position');
            }
            if (! Schema::hasColumn('external_agent_lifestyle_submissions', 'target_ownership')) {
                $table->string('target_ownership', 32)->nullable()->after('target_role');
            }
        });
    }

    public function down(): void
    {
        Schema::table('external_agent_lifestyle_submissions', function (Blueprint $table): void {
            foreach (['target_ownership', 'target_role'] as $column) {
                if (Schema::hasColumn('external_agent_lifestyle_submissions', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
