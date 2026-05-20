<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('tsrs', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->enum('method',['Resp','waterfall','agile','ops','Finance']);
            $table->integer('expect_hours');
            $table->integer('actual_hours')->nullable();
            $table->decimal('factor', 8, 2)->nullable()->default(1.00);
            $table->integer('est_hours')->nullable();
            $table->integer('KPI')->nullable();
            $table->integer('notification_cycle')->nullable();
            $table->enum('case',['Normal','edit','redesign'])->default('Normal');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tsrs');
    }
};
