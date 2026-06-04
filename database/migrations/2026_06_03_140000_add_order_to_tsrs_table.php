<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Admin/PM-controlled display order for the TSR catalog (/tsr-page
     * drag-and-drop). Sorted ascending, with `name` as the tiebreak. Main and
     * subtask TSRs each reorder within their own table.
     */
    public function up(): void
    {
        Schema::table('tsrs', function (Blueprint $table) {
            $table->integer('order')->default(0)->after('parent_tsr_id');
        });

        // Seed the order from id so the catalog keeps its current
        // (creation / seeder) sequence instead of all collapsing to 0.
        DB::table('tsrs')->update(['order' => DB::raw('id')]);
    }

    public function down(): void
    {
        Schema::table('tsrs', function (Blueprint $table) {
            $table->dropColumn('order');
        });
    }
};
