<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Singleton overlay for the four-rule factor model. `config/factors.php`
        // stays the immutable default; admin edits live here as a JSON payload
        // that FactorRegistry deep-merges over the defaults at boot. One row only
        // (id = 1, enforced in code via updateOrCreate) — no per-tenant rows.
        Schema::create('factor_settings', function (Blueprint $table) {
            $table->id();
            // The overridden subset of the factors tree (case/area/lod/priority/kpi).
            // Anything absent falls back to the config defaults.
            $table->json('payload');
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factor_settings');
    }
};
