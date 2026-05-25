<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Adds a new role: `freelancer_lead` — the supervisor of the
     * freelancer pool. Read-only oversight of every freelancer's /sheet
     * queue; cannot assign, edit, or close their tasks (that stays with
     * admin/pm). Concurrent engineer role expected via secondary_roles —
     * the lead is usually a senior engineer themselves and shows up in
     * the TSR eligibility picker via the engineer hat.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE users MODIFY COLUMN role ENUM('admin', 'engineer', 'accountant', 'freelancer', 'pm', 'business developer', 'freelancer_lead') NOT NULL DEFAULT 'engineer'");
        DB::statement("ALTER TABLE user_roles MODIFY COLUMN role ENUM('admin', 'engineer', 'accountant', 'freelancer', 'pm', 'business developer', 'freelancer_lead') NOT NULL");
    }

    public function down(): void
    {
        // Demote any users currently holding the new role before dropping
        // it from the enum, otherwise MySQL refuses with "Data truncated".
        DB::table('users')->where('role', 'freelancer_lead')->update(['role' => 'engineer']);
        DB::table('user_roles')->where('role', 'freelancer_lead')->delete();

        DB::statement("ALTER TABLE users MODIFY COLUMN role ENUM('admin', 'engineer', 'accountant', 'freelancer', 'pm', 'business developer') NOT NULL DEFAULT 'engineer'");
        DB::statement("ALTER TABLE user_roles MODIFY COLUMN role ENUM('admin', 'engineer', 'accountant', 'freelancer', 'pm', 'business developer') NOT NULL");
    }
};
