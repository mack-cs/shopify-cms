<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('external_agent_lifestyle_submissions', 'rejection_reason')) {
            Schema::table('external_agent_lifestyle_submissions', function (Blueprint $table): void {
                $table->text('rejection_reason')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('external_agent_lifestyle_submissions', 'rejection_reason')) {
            Schema::table('external_agent_lifestyle_submissions', function (Blueprint $table): void {
                $table->dropColumn('rejection_reason');
            });
        }
    }
};
