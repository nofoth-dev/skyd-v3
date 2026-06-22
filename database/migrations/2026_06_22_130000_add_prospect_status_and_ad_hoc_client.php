<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two linked additions for the "add task → office / existing client / new
 * prospect" flow:
 *
 *   1. clients.status (client | prospect) — a "potential client" is just a
 *      clients row flagged `prospect`. Convert-in-place flips it to `client`
 *      (keeps the row + its logged tasks + history). Existing rows default to
 *      `client`.
 *   2. ad_hoc_tasks.client_id — an extra task may optionally belong to a client
 *      (existing or a freshly-created prospect). Null = pure office/internal
 *      extra. No project is created until the prospect is converted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->enum('status', ['client', 'prospect'])->default('client')->after('phone');
        });

        Schema::table('ad_hoc_tasks', function (Blueprint $table) {
            $table->foreignId('client_id')->nullable()->after('assigned_to')
                ->constrained('clients')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ad_hoc_tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('client_id');
        });
        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn('status');
        });
    }
};
