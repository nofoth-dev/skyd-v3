<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class WorkflowTemplate extends Model
{
    protected $fillable = [
        'name',
        'description',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function tasks(): HasMany
    {
        return $this->hasMany(WorkflowTemplateTask::class, 'template_id')->orderBy('order');
    }

    public function workflows(): HasMany
    {
        return $this->hasMany(Workflow::class, 'template_id');
    }

    /**
     * Instantiate this template on a project: create the project's workflow
     * (1:1 enforced) and clone each template task as a WorkflowTask.
     */
    public function applyToProject(Project $project): Workflow
    {
        return DB::transaction(function () use ($project) {
            if ($project->workflow) {
                throw new \DomainException('Project already has a workflow. Delete it first to re-apply a template.');
            }

            $workflow = Workflow::create([
                'project_id'  => $project->id,
                'template_id' => $this->id,
                'name'        => $project->name . ' — ' . $this->name,
                'description' => $this->description,
                'status'      => 'pending',
            ]);

            // Only top-level template tasks become workflow tasks. Any
            // subtasks come from the TSR catalog automatically via the
            // WorkflowTask::created hook — templates don't define subtasks
            // anymore.
            $idMap = []; // template_task_id → workflow_task_id
            $templateTasks = $this->tasks()->whereNull('parent_id')->orderBy('order')->get();

            foreach ($templateTasks as $templateTask) {
                $task = WorkflowTask::create([
                    'workflow_id' => $workflow->id,
                    'tsr_id'      => $templateTask->tsr_id,
                    'name'        => $templateTask->name,
                    'description' => $templateTask->description,
                    'order'       => $templateTask->order,
                    // case is intentionally NOT copied from template — it's a per-task
                    // scope decision the engineer makes during the actual work.
                    'case'        => 'Normal',
                    'status'      => 'locked',
                ]);
                $idMap[$templateTask->id] = $task->id;
            }

            // Clone the template's DAG edges (workflow_template_task_dependencies)
            // into the runtime workflow_task_dependencies table using the id map.
            foreach ($templateTasks as $templateTask) {
                $prereqIds = $templateTask->prerequisites()
                    ->pluck('workflow_template_tasks.id')
                    ->map(fn ($id) => $idMap[$id] ?? null)
                    ->filter()
                    ->all();

                if (! empty($prereqIds)) {
                    WorkflowTask::find($idMap[$templateTask->id])
                        ?->prerequisites()
                        ->sync($prereqIds);
                }
            }

            // Auto-start ONLY once the project has a start_date. A project with
            // no start_date is materialised with its tasks LOCKED; setting the
            // start_date later (Project::updated hook) starts the workflow and
            // opens+auto-starts the first task. If the project already has a
            // start_date (set at creation), start immediately.
            if ($project->start_date) {
                $workflow->refresh()->start();
            }

            return $workflow;
        });
    }
}
