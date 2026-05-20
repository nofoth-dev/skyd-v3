<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workflow_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->enum('tier', ['vip', 'diamond', 'golden'])->nullable();
            $table->text('description')->nullable();
            $table->enum('top_level_mode', ['sequential', 'parallel'])->default('sequential');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('workflow_template_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('workflow_templates')->cascadeOnDelete();
            $table->foreignId('tsr_id')->nullable()->constrained('tsrs')->nullOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->unsignedInteger('order')->default(0);
            $table->enum('children_mode', ['sequential', 'parallel'])->default('parallel');
            $table->timestamps();

            $table->index(['template_id', 'order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_template_tasks');
        Schema::dropIfExists('workflow_templates');
    }
};
