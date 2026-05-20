<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Subtasks live in their own table. workflow_tasks now stores only the
     * "root" tasks of a workflow (the things with case/method/factor/hours);
     * subtasks reference their owning main task and carry only what they
     * actually own — name, assignee, status, employee status, and a slice of
     * the parent's hours.
     */
    public function up(): void
    {
        Schema::create('subtasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('workflow_tasks')->cascadeOnDelete();
            $table->foreignId('tsr_id')->nullable()->constrained('tsrs')->nullOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->unsignedInteger('order')->default(0);
            $table->enum('status', ['locked', 'open', 'in_progress', 'done', 'skipped'])->default('locked');
            $table->enum('employee_status', ['to_do', 'in_progress', 'done'])->default('to_do');
            $table->date('assigned_date')->nullable();
            $table->decimal('expected_hours', 8, 2)->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['task_id', 'order']);
            $table->index(['assigned_to', 'assigned_date']);
        });

        // Move any existing nested workflow_tasks rows into the new table so
        // we don't lose seed/runtime data.
        $children = DB::table('workflow_tasks')
            ->whereNotNull('parent_id')
            ->orderBy('parent_id')
            ->orderBy('order')
            ->orderBy('id')
            ->get();

        foreach ($children as $c) {
            DB::table('subtasks')->insert([
                'task_id'         => $c->parent_id,
                'tsr_id'          => $c->tsr_id,
                'assigned_to'     => $c->assigned_to,
                'name'            => $c->name,
                'description'     => $c->description,
                'order'           => $c->order,
                'status'          => $c->status,
                'employee_status' => $c->employee_status,
                'assigned_date'   => $c->assigned_date,
                'expected_hours'  => $c->expected_hours,
                'opened_at'       => $c->opened_at,
                'started_at'      => $c->started_at,
                'completed_at'    => $c->completed_at,
                'created_at'      => $c->created_at,
                'updated_at'      => $c->updated_at,
            ]);
        }

        // Now delete the migrated rows from workflow_tasks and drop parent_id.
        DB::table('workflow_tasks')->whereNotNull('parent_id')->delete();

        Schema::table('workflow_tasks', function (Blueprint $table) {
            $table->dropForeign(['parent_id']);
            $table->dropIndex(['workflow_id', 'parent_id', 'order']);
            $table->dropColumn('parent_id');
        });
    }

    public function down(): void
    {
        Schema::table('workflow_tasks', function (Blueprint $table) {
            $table->foreignId('parent_id')->nullable()->after('workflow_id')
                ->constrained('workflow_tasks')->cascadeOnDelete();
            $table->index(['workflow_id', 'parent_id', 'order']);
        });

        Schema::dropIfExists('subtasks');
    }
};
