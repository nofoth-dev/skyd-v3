<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Extras (ad-hoc tasks) gain the two-base hour model used everywhere else:
 *   - `client_hours`  (was `hours`) — the billed Client h / K.
 *   - `actual_hours`  — the firm's real effort (mirrors tsrs.actual_hours).
 * Plus an optional `tsr_id` so an extra can be spun off a single TSR from the
 * catalog without belonging to any workflow — picking the TSR pre-fills the
 * name + both hour bases. Both hour columns stay RAW (no FactorCalculator math:
 * extras have no project, so no area/LOD/priority/case factors apply).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Rename first (preserves the existing single value as the Client h).
        Schema::table('ad_hoc_tasks', function (Blueprint $table) {
            $table->renameColumn('hours', 'client_hours');
        });

        Schema::table('ad_hoc_tasks', function (Blueprint $table) {
            $table->decimal('actual_hours', 8, 2)->nullable()->after('client_hours');
            // Optional source TSR — null = free-form extra. nullOnDelete so
            // removing a TSR from the catalog leaves the logged extra intact.
            $table->foreignId('tsr_id')->nullable()->after('assigned_to')
                ->constrained('tsrs')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ad_hoc_tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tsr_id');
            $table->dropColumn('actual_hours');
        });
        Schema::table('ad_hoc_tasks', function (Blueprint $table) {
            $table->renameColumn('client_hours', 'hours');
        });
    }
};
