<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Subtask TSRs belong UNDER a specific main TSR — e.g. "MEP — Floor 2"
     * is a subtask of "MEP / Arch 2-3". Method/factor still come from the
     * parent; this link records which one.
     */
    public function up(): void
    {
        Schema::table('tsrs', function (Blueprint $table) {
            $table->foreignId('parent_tsr_id')->nullable()->after('kind')
                ->constrained('tsrs')->nullOnDelete();
            $table->index('parent_tsr_id');
        });
    }

    public function down(): void
    {
        Schema::table('tsrs', function (Blueprint $table) {
            $table->dropForeign(['parent_tsr_id']);
            $table->dropIndex(['parent_tsr_id']);
            $table->dropColumn('parent_tsr_id');
        });
    }
};
