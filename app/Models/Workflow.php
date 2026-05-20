<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Workflow extends Model
{
    protected $fillable = [
        'tsr_id',
        'project_id',
        'template_id',
        'name',
        'description',
        'status',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Project status tracks workflow lifecycle. Project::saving snaps
        // unsupported "in_progress without workflow" rows down to `hold` —
        // here we promote them back up once the workflow actually exists
        // and starts running, so the CRM/Projects pages reflect reality.
        static::saved(function (Workflow $workflow) {
            if (! $workflow->project_id) {
                return;
            }
            $project = $workflow->project()->first();
            if (! $project) {
                return;
            }

            $statusJustWentLive = $workflow->wasRecentlyCreated
                ? $workflow->status === 'in_progress'
                : ($workflow->wasChanged('status') && $workflow->status === 'in_progress');
            $statusJustCompleted = $workflow->wasChanged('status') && $workflow->status === 'completed';

            if ($statusJustWentLive && $project->status === 'hold') {
                $project->status = 'in_progress';
                $project->saveQuietly();
            }
            if ($statusJustCompleted && in_array($project->status, ['in_progress', 'hold'], true)) {
                $project->status = 'done';
                $project->saveQuietly();
            }
        });
    }

    public function tsr(): BelongsTo
    {
        return $this->belongsTo(Tsr::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(WorkflowTemplate::class, 'template_id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(WorkflowTask::class);
    }

    /**
     * Every WorkflowTask is now a "root" task — subtasks live in their own
     * table (see migration 2026_05_19_102527) so workflow_tasks.parent_id
     * no longer exists. Method kept under its historical name so existing
     * callers (e.g. start()) don't have to rename, but it's now identical
     * to tasks() ordered by `order`. The previous `whereNull('parent_id')`
     * filter blew up template apply with "Unknown column 'parent_id'".
     */
    public function rootTasks(): HasMany
    {
        return $this->hasMany(WorkflowTask::class)->orderBy('order');
    }

    public function start(): void
    {
        if ($this->status !== 'pending') {
            return;
        }

        // Starting a workflow that has zero tasks creates an absurd state:
        // the workflow flips to in_progress (and via the Project hook drags
        // the project with it) but there's no actual work to do. Refuse
        // here so the user has to add tasks (or apply a template) first.
        if ($this->tasks()->count() === 0) {
            throw new \DomainException(
                'This workflow has no tasks. Add tasks (or apply a template) before starting.'
            );
        }

        $this->update([
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        // Open every top-level task that has no unmet prerequisites — these
        // are the entry points of the DAG. Each one's children (if any) open
        // automatically through openIfReady's phase logic.
        foreach ($this->rootTasks()->get() as $task) {
            $task->openIfReady();
        }
    }

    public function refreshCompletion(): void
    {
        $hasOpen = $this->tasks()
            ->whereIn('status', ['locked', 'open', 'in_progress'])
            ->exists();

        if (! $hasOpen && $this->status !== 'completed') {
            $this->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);
        }
    }
}
