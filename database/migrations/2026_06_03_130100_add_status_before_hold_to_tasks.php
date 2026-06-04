<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a project is put on `hold`, every active (open / in_progress) task and
 * subtask is locked so it drops out of the engineers' queues — but we stash
 * the status it held just before the pause here, so resuming the project
 * restores each row to exactly where it was. Null = the row wasn't touched by
 * a hold (the normal case).
 *
 * Kept as a plain nullable string rather than mirroring the status enum: it
 * only ever stores 'open' / 'in_progress', and a string sidesteps a second
 * enum ALTER if the status set ever changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflow_tasks', function (Blueprint $table) {
            $table->string('status_before_hold')->nullable()->after('status');
        });

        Schema::table('subtasks', function (Blueprint $table) {
            $table->string('status_before_hold')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('workflow_tasks', function (Blueprint $table) {
            $table->dropColumn('status_before_hold');
        });

        Schema::table('subtasks', function (Blueprint $table) {
            $table->dropColumn('status_before_hold');
        });
    }
};
