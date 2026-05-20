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

    public function rootTasks(): HasMany
    {
        return $this->hasMany(WorkflowTask::class)
            ->whereNull('parent_id')
            ->orderBy('order');
    }

    public function start(): void
    {
        if ($this->status !== 'pending') {
            return;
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
