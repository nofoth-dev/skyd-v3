<?php

namespace App\Models;

use App\Notifications\CaseRequestDecidedNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class TaskCaseRequest extends Model
{
    protected $fillable = [
        'task_id',
        'requested_by',
        'from_case',
        'to_case',
        'reason',
        'status',
        'reviewed_by',
        'review_note',
        'reviewed_at',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime',
    ];

    public function task(): BelongsTo
    {
        return $this->belongsTo(WorkflowTask::class, 'task_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function approve(User $reviewer, ?string $note = null): void
    {
        if ($this->status !== 'pending') {
            throw new \DomainException('Request is not pending.');
        }

        DB::transaction(function () use ($reviewer, $note) {
            $task = $this->task()->first();

            // Update the underlying task — this triggers the WorkflowTask::updating
            // hook which recomputes expected_hours via FactorCalculator. Reset
            // employee_status so the assignee can resume work under the new
            // case (the engineer is otherwise locked out once they hit "done").
            $task->case = $this->to_case;
            $task->employee_status = 'to_do';

            // If the task itself was closed (admin marked the phase done),
            // the engineer still can't act on it after the case flip — the
            // WorkflowTaskController::update path rejects locked/done. Bump
            // it back to in_progress and clear the completion stamp so the
            // re-work the engineer asked for is actually unblocked.
            if ($task->status === 'done') {
                $task->status = 'in_progress';
                $task->completed_at = null;
            }

            $task->save();

            $this->update([
                'status'      => 'approved',
                'reviewed_by' => $reviewer->id,
                'review_note' => $note,
                'reviewed_at' => now(),
            ]);
        });

        $this->notifyRequester();
    }

    public function reject(User $reviewer, ?string $note = null): void
    {
        if ($this->status !== 'pending') {
            throw new \DomainException('Request is not pending.');
        }

        // Approve uses a transaction; reject should match for consistency
        // — the status flip and the audit fields are conceptually one
        // event. Cheap insurance even though reject doesn't cascade today.
        DB::transaction(function () use ($reviewer, $note) {
            $this->update([
                'status'      => 'rejected',
                'reviewed_by' => $reviewer->id,
                'review_note' => $note,
                'reviewed_at' => now(),
            ]);
        });

        $this->notifyRequester();
    }

    protected function notifyRequester(): void
    {
        $user = $this->requester()->first();
        if (! $user) return;

        $this->loadMissing(['task.workflow.project']);
        Notification::send($user, new CaseRequestDecidedNotification($this));
    }
}
