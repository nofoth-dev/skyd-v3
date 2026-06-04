<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Project status overhaul:
 *   - drop the legacy `issues` state (the firm never used it as a distinct
 *     lifecycle — work-with-problems is just in_progress), and
 *   - add `waiting`: the engineer finished the task but we're now blocked on
 *     an external party (typically the municipality) responding. Work is done
 *     on our side; the project sits in `waiting` until the reply lands.
 *
 * Plus the columns that back the new `hold` workflow:
 *   - hold_reason       : why the project was paused (required when holding)
 *   - hold_until        : when the pause is meant to end (a date)
 *   - hold_notified_at  : set once the hold has expired and admin/PM have been
 *                         pinged, so the daily `holds:notify-expired` command
 *                         doesn't re-notify every run. Cleared whenever a fresh
 *                         hold is set or the project is resumed.
 */
return new class extends Migration
{
    public function up(): void
    {
        // No surviving `issues` rows are expected (the firm only ever used
        // in_progress), but remap defensively before the value disappears
        // from the enum or the ALTER would reject the existing data.
        DB::table('projects')->where('status', 'issues')->update(['status' => 'in_progress']);

        DB::statement(
            "ALTER TABLE projects MODIFY COLUMN status "
            . "ENUM('in_progress', 'waiting', 'done', 'declined', 'hold') "
            . "NOT NULL DEFAULT 'in_progress'"
        );

        Schema::table('projects', function (Blueprint $table) {
            $table->text('hold_reason')->nullable()->after('priority');
            $table->date('hold_until')->nullable()->after('hold_reason');
            $table->timestamp('hold_notified_at')->nullable()->after('hold_until');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn(['hold_reason', 'hold_until', 'hold_notified_at']);
        });

        // `waiting` had no equivalent in the old enum — fold it back into
        // in_progress so the narrowed enum accepts every row.
        DB::table('projects')->where('status', 'waiting')->update(['status' => 'in_progress']);

        DB::statement(
            "ALTER TABLE projects MODIFY COLUMN status "
            . "ENUM('in_progress', 'issues', 'done', 'declined', 'hold') "
            . "NOT NULL DEFAULT 'in_progress'"
        );
    }
};
