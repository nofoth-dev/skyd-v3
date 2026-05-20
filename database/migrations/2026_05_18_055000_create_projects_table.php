<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->enum('status', ['in_progress', 'issues', 'done', 'declined', 'hold'])
                ->default('in_progress');
            $table->date('sign_date')->nullable();
            $table->date('start_date')->nullable();
            $table->enum('lod', ['200', '300', '400'])->default('400');
            $table->unsignedInteger('area')->default(400);
            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('projects');
    }
};
