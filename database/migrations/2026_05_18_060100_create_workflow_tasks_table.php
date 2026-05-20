<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workflow_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workflow_id')->constrained('workflows')->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('workflow_tasks')->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('position')->nullable();
            $table->unsignedInteger('order')->default(0);
            $table->enum('status', ['locked', 'open', 'in_progress', 'done', 'skipped'])->default('locked');
            $table->enum('children_mode', ['sequential', 'parallel'])->default('parallel');
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('tsr_id')->nullable()->constrained('tsrs')->nullOnDelete();
            $table->enum('case', ['Normal', 'edit', 'redesign'])->default('Normal');
            $table->date('assigned_date')->nullable();
            $table->decimal('expected_hours', 8, 2)->nullable();
            $table->decimal('employee_hours_factor', 6, 3)->default(1.000);
            $table->dateTime('client_expected_finish')->nullable();
            $table->dateTime('actual_expected_finish')->nullable();
            $table->dateTime('manual_override_finish')->nullable();
            $table->integer('delay_working_days')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['workflow_id', 'parent_id', 'order']);
            $table->index(['workflow_id', 'status']);
            $table->index(['assigned_to', 'assigned_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_tasks');
    }
};
