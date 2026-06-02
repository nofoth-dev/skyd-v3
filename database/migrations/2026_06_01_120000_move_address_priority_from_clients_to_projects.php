<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Move `address` and `priority` from clients → projects.
 *
 * Priority already lived on projects (added 2026_05_19) with a runtime
 * fallback to the client's value. The firm wants priority to belong to the
 * project outright — it's the project's complexity/urgency that compresses
 * the client-promised hours, and one client can run several projects at
 * different urgencies. Address is a project site location, not a client-wide
 * attribute, so it moves too.
 *
 * This drops both columns from clients and adds `address` to projects
 * (priority is left as-is on projects). Existing client addresses are
 * back-filled onto every project under that client before the column goes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('projects', 'address')) {
            Schema::table('projects', function (Blueprint $table) {
                $table->string('address')->nullable()->after('area');
            });
        }

        // Back-fill: seed each project's address from its client so no data
        // is lost when the client column is dropped. Only touch projects that
        // don't already carry an address of their own.
        DB::table('projects')
            ->join('clients', 'clients.id', '=', 'projects.client_id')
            ->whereNull('projects.address')
            ->whereNotNull('clients.address')
            ->update(['projects.address' => DB::raw('clients.address')]);

        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn(['address', 'priority']);
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->string('address')->nullable();
            $table->enum('priority', ['standard', 'priority', 'critical'])->default('standard');
        });

        // Best-effort restore: lift any project address back onto its client.
        DB::table('clients')
            ->join('projects', 'projects.client_id', '=', 'clients.id')
            ->whereNull('clients.address')
            ->whereNotNull('projects.address')
            ->update(['clients.address' => DB::raw('projects.address')]);

        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn('address');
        });
    }
};
