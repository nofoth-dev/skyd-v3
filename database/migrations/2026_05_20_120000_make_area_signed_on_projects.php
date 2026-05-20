<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * FactorCalculator::kpiPoint treats area === -1 as the sentinel for
     * "area doesn't apply to this project" (no area adjustment, no case
     * factor — pure baseline × scale). The column was created as
     * unsignedInteger though, which rejects -1 at the DB level, leaving
     * that whole branch dead code. Make the column signed so the sentinel
     * actually works.
     */
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->integer('area')->default(400)->change();
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->unsignedInteger('area')->default(400)->change();
        });
    }
};
