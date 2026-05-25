<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class WorkflowTemplateTask extends Model
{
    protected $fillable = [
        'template_id',
        'parent_id',
        'tsr_id',
        'name',
        'description',
        'order',
    ];

    protected static function booted(): void
    {
        // Auto-propagate template structure changes (new tasks, reorders)
        // into every live workflow that was instantiated from this template.
        // Without this hook the admin's edit dies at the template level —
        // existing project workflows keep their stale snapshot and the
        // accountant never sees the new "Last Payment Followup" row, etc.
        //
        // Non-destructive (mirrors Workflow::syncFromTemplate): only adds
        // and reorders. A template-task DELETE intentionally does NOT
        // cascade — engineers may already be working on the task in a
        // project, and silent removal would lose that work. To prune
        // deleted-template rows, admin can manually remove them from each
        // workflow via the project page.
        $cascade = function (WorkflowTemplateTask $task) {
            $template = $task->template()->with('workflows')->first();
            if (! $template) {
                return;
            }
            foreach ($template->workflows as $workflow) {
                $workflow->syncFromTemplate();
            }
        };

        static::saved($cascade);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(WorkflowTemplate::class, 'template_id');
    }

    public function tsr(): BelongsTo
    {
        return $this->belongsTo(Tsr::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('order');
    }

    /**
     * Template-level prerequisites — other template tasks that must complete
     * before this one. Cloned to runtime workflow_task_dependencies on apply.
     */
    public function prerequisites(): BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'workflow_template_task_dependencies',
            'task_id',
            'depends_on_task_id'
        );
    }

    public function dependents(): BelongsToMany
    {
        return $this->belongsToMany(
            self::class,
            'workflow_template_task_dependencies',
            'depends_on_task_id',
            'task_id'
        );
    }
}
