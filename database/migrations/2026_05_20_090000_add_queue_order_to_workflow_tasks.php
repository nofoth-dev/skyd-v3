<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflow_tasks', function (Blueprint $table) {
            // Admin-controlled position inside an assignee's queue. Null means
            // "no manual override" — the scheduler falls back to assigned_date
            // then id (the pre-drag-and-drop default).
            $table->unsignedInteger('queue_order')->nullable()->after('assigned_date');
            $table->index(['assigned_to', 'queue_order']);
        });
    }

    public function down(): void
    {
        Schema::table('workflow_tasks', function (Blueprint $table) {
            $table->dropIndex(['assigned_to', 'queue_order']);
            $table->dropColumn('queue_order');
        });
    }
};
