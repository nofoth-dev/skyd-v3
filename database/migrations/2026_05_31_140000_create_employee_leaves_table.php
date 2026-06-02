<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_leaves', function (Blueprint $table) {
            $table->id();
            // The employee on leave. One row per calendar day so the scheduler
            // can answer "is date X a leave for user Y?" with a constant-time
            // set lookup. Multi-day leaves explode into N rows on submit.
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('date');
            // Free-text reason ("Annual leave", "Sick", "Personal"). Not used
            // for math — just shown in the calendar tooltip + list.
            $table->string('reason')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // One leave per user per day — adding the same day twice is a
            // no-op (updateOrCreate in the controller).
            $table->unique(['user_id', 'date']);
            $table->index('date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_leaves');
    }
};
