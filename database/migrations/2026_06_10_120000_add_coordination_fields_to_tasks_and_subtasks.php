<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Coordination feature (2026-06-10). Two new columns on both task tables so the
 * /coordination page and the recurring `coordination:notify-cycles` reminder
 * have somewhere to live:
 *
 *   coordination_sent        — a MANUAL tracking flag the coordinator ticks once
 *                              data/documents were sent to the client or a third
 *                              party (e.g. the municipality). It has ZERO effect
 *                              on scheduling or hours — deliberately kept out of
 *                              WorkflowTask::$scheduleFields / Subtask $watched.
 *   coordination_notified_at — guard/anchor for the recurring cycle reminder
 *                              (the analog of projects.hold_notified_at). The
 *                              command re-fires every `tsrs.notification_cycle`
 *                              days off this stamp until admin/PM act.
 *
 * The cycle DURATION itself lives on the already-existing tsrs.notification_cycle
 * column (added but unused since 2026_05_18) — this migration does not touch it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflow_tasks', function (Blueprint $table) {
            $table->boolean('coordination_sent')->default(false)->after('completed_at');
            $table->timestamp('coordination_notified_at')->nullable()->after('coordination_sent');
        });

        Schema::table('subtasks', function (Blueprint $table) {
            $table->boolean('coordination_sent')->default(false)->after('completed_at');
            $table->timestamp('coordination_notified_at')->nullable()->after('coordination_sent');
        });
    }

    public function down(): void
    {
        Schema::table('workflow_tasks', function (Blueprint $table) {
            $table->dropColumn(['coordination_sent', 'coordination_notified_at']);
        });

        Schema::table('subtasks', function (Blueprint $table) {
            $table->dropColumn(['coordination_sent', 'coordination_notified_at']);
        });
    }
};
