<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The "finance" role was a naming mistake — it actually describes the
     * accountant (محاسب): tracks project payment receipts, marks instalments
     * as collected, watches the financial side of a project's completion.
     * Method-level "Finance" on TSRs is a separate concept (any role can be
     * assigned a Finance-method task), so this rename only touches the role
     * enum, not TSR methods.
     *
     * MySQL enums can't be reordered in place, so we widen → migrate → narrow.
     */
    public function up(): void
    {
        // 1. Widen both enums so 'finance' and 'accountant' coexist briefly.
        DB::statement("ALTER TABLE users MODIFY COLUMN role ENUM('admin', 'engineer', 'finance', 'accountant', 'freelancer', 'pm', 'business developer') NOT NULL DEFAULT 'engineer'");
        DB::statement("ALTER TABLE user_roles MODIFY COLUMN role ENUM('admin', 'engineer', 'finance', 'accountant', 'freelancer', 'pm', 'business developer') NOT NULL");

        // 2. Migrate existing rows.
        DB::table('users')->where('role', 'finance')->update(['role' => 'accountant']);
        DB::table('user_roles')->where('role', 'finance')->update(['role' => 'accountant']);

        // 3. Drop 'finance' from the enums.
        DB::statement("ALTER TABLE users MODIFY COLUMN role ENUM('admin', 'engineer', 'accountant', 'freelancer', 'pm', 'business developer') NOT NULL DEFAULT 'engineer'");
        DB::statement("ALTER TABLE user_roles MODIFY COLUMN role ENUM('admin', 'engineer', 'accountant', 'freelancer', 'pm', 'business developer') NOT NULL");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE users MODIFY COLUMN role ENUM('admin', 'engineer', 'finance', 'accountant', 'freelancer', 'pm', 'business developer') NOT NULL DEFAULT 'engineer'");
        DB::statement("ALTER TABLE user_roles MODIFY COLUMN role ENUM('admin', 'engineer', 'finance', 'accountant', 'freelancer', 'pm', 'business developer') NOT NULL");

        DB::table('users')->where('role', 'accountant')->update(['role' => 'finance']);
        DB::table('user_roles')->where('role', 'accountant')->update(['role' => 'finance']);

        DB::statement("ALTER TABLE users MODIFY COLUMN role ENUM('admin', 'engineer', 'finance', 'freelancer', 'pm', 'business developer') NOT NULL DEFAULT 'engineer'");
        DB::statement("ALTER TABLE user_roles MODIFY COLUMN role ENUM('admin', 'engineer', 'finance', 'freelancer', 'pm', 'business developer') NOT NULL");
    }
};
