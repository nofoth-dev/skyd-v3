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
