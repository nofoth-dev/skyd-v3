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
        // Empty workflows shouldn't auto-flip to completed — that cascades
        // into Project::status = 'done' via the saved hook, marking a
        // project "Done" with literally zero recorded work. Require at
        // least one task on the books before considering the workflow
        // finished.
        $taskCount = $this->tasks()->count();
        if ($taskCount === 0) {
            return;
        }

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

    /**
     * Pull template structure (new tasks + new order) into this workflow.
     * Templates are normally a one-shot clone at applyToProject() time, but
     * when an admin edits the template later (adds "Last Payment Followup"
     * to Diamond, reorders the rows), the existing workflows don't see it
     * until this method runs.
     *
     * Non-destructive:
     *   - ADDS tasks present in the template but not in this workflow
     *     (matched by tsr_id so a renamed workflow task isn't duplicated).
     *   - REORDERS matching tasks so their `order` reflects the template's
     *     current sequence. The scheduler picks up the change on its next
     *     recompute.
     *   - LEAVES extra workflow tasks (custom ones with no template match,
     *     or rows with null tsr_id) appended after the template block in
     *     their original relative order. Never deletes, never renames.
     *
     * Returns: ['added' => [...], 'reordered' => N, 'kept_custom' => N].
     */
    public function syncFromTemplate(): array
    {
        $report = ['added' => [], 'reordered' => 0, 'kept_custom' => 0];

        if (! $this->template_id) {
            return $report;
        }
        $template = $this->template()->with(['tasks' => fn ($q) => $q->orderBy('order')])->first();
        if (! $template) {
            return $report;
        }

        $existingByTsr = $this->tasks()
            ->whereNotNull('tsr_id')
            ->get()
            ->keyBy('tsr_id');

        $position = 0;
        foreach ($template->tasks as $tt) {
            if (! $tt->tsr_id) {
                continue; // ambiguous — skip rather than risk a dupe match
            }

            $existing = $existingByTsr->get($tt->tsr_id);
            if ($existing) {
                // Already in the workflow — just realign the order.
                if ((int) $existing->order !== $position) {
                    $existing->update(['order' => $position]);
                    $report['reordered']++;
                }
            } else {
                // Missing — clone it in at the same template position. Start
                // it `locked`: the DAG edges below (syncPrerequisitesFromTemplate)
                // run after this loop, so opening here would short-circuit
                // any prereqs the new task is supposed to wait on. The
                // WorkflowTask::created hook calls openIfReady() once the
                // workflow's already past 'pending', which is the right
                // entry point — it honours prerequisites.
                $created = WorkflowTask::create([
                    'workflow_id' => $this->id,
                    'tsr_id'      => $tt->tsr_id,
                    'name'        => $tt->name,
                    'description' => $tt->description,
                    'order'       => $position,
                    'case'        => 'Normal',
                    'status'      => 'locked',
                ]);
                $report['added'][] = $created;
            }
            $position++;
        }

        // Anything in the workflow without a matching template task — null
        // tsr_id rows, or TSRs the template no longer references — gets
        // pushed to the end so the template block stays contiguous. We
        // never delete; the engineer might be relying on that custom task.
        $extras = $this->tasks()
            ->where(function ($q) use ($template) {
                $templateTsrIds = $template->tasks->pluck('tsr_id')->filter()->all();
                $q->whereNull('tsr_id');
                if (! empty($templateTsrIds)) {
                    $q->orWhereNotIn('tsr_id', $templateTsrIds);
                }
            })
            ->orderBy('order')
            ->orderBy('id')
            ->get();

        foreach ($extras as $extra) {
            if ((int) $extra->order !== $position) {
                $extra->update(['order' => $position]);
            }
            $position++;
            $report['kept_custom']++;
        }

        // Sync the DAG edges (the "Needs" column on /templates). Without
        // this, reordering tasks works but engineer rows stay all-open or
        // all-locked the way the original apply left them — the cascade
        // ("when A is done, B opens") never re-wires. We rebuild from the
        // template every time: it's the source of truth for structure.
        $report['edges_synced'] = $this->syncPrerequisitesFromTemplate($template);

        // Now that DAG edges are in place, open every newly-added task whose
        // prereqs are actually satisfied.
        //
        // The WorkflowTask::created hook ran openIfReady() at create time —
        // before DAG edges existed — and may have wrongly opened a task via
        // the sequential fallback (previous-by-order is done). Without the
        // force-relock below, that wrong-open is sticky: openIfReady early-
        // returns on any non-locked task, so the next call sees status=open
        // and does nothing. Reset to locked first, then re-evaluate with
        // the real prereqs now in place.
        foreach ($report['added'] as $created) {
            $fresh = $created->fresh();
            if (! $fresh) continue;
            if (in_array($fresh->status, ['open', 'in_progress'], true)) {
                $fresh->status = 'locked';
                $fresh->saveQuietly();
                $fresh->refresh();
            }
            $fresh->openIfReady();
        }

        return $report;
    }

    /**
     * Rebuild every workflow task's prerequisites pivot to match the
     * template's current DAG. Tasks are matched by tsr_id (template task
     * tsr_id → workflow task tsr_id) so renames don't break the mapping.
     *
     * Returns the count of edges actually changed so callers can report
     * "rewired N prerequisites" without us having to track each diff.
     */
    private function syncPrerequisitesFromTemplate(WorkflowTemplate $template): int
    {
        // tsr_id → workflow_task.id (need this map to translate template
        // prereqs into runtime prereqs).
        $workflowByTsr = $this->tasks()
            ->whereNotNull('tsr_id')
            ->get()
            ->keyBy('tsr_id');

        // template_task.id → workflow_task.id, via shared tsr_id.
        $templateToWorkflow = [];
        foreach ($template->tasks as $tt) {
            if ($tt->tsr_id && $workflowByTsr->has($tt->tsr_id)) {
                $templateToWorkflow[$tt->id] = $workflowByTsr[$tt->tsr_id]->id;
            }
        }

        $changed = 0;
        foreach ($template->tasks as $tt) {
            $workflowTaskId = $templateToWorkflow[$tt->id] ?? null;
            if (! $workflowTaskId) {
                continue; // template task with no matching workflow task — skip
            }

            $newPrereqIds = $tt->prerequisites()
                ->pluck('workflow_template_tasks.id')
                ->map(fn ($id) => $templateToWorkflow[$id] ?? null)
                ->filter()
                ->values()
                ->all();

            $task = $workflowByTsr->where('id', $workflowTaskId)->first()
                ?? WorkflowTask::find($workflowTaskId);
            if (! $task) {
                continue;
            }

            $currentPrereqIds = $task->prerequisites()->pluck('workflow_tasks.id')->sort()->values()->all();
            sort($newPrereqIds);

            if ($currentPrereqIds !== $newPrereqIds) {
                $task->prerequisites()->sync($newPrereqIds);
                $changed++;
            }
        }

        return $changed;
    }
}
