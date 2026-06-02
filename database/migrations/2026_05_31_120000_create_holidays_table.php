<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('holidays', function (Blueprint $table) {
            $table->id();
            // The off-day itself. One row per calendar day so the scheduler
            // can answer "is date X a holiday?" with a constant-time set
            // lookup. Multi-day holidays (e.g. 3 days of Eid) are stored
            // as 3 rows; the admin UI explodes a range on submit.
            $table->date('date')->unique();
            // Human label shown in the admin list ("Eid Al-Fitr · Day 1",
            // "National Day"). Not used for math.
            $table->string('name');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('holidays');
    }
};
