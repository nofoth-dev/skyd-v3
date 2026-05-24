<?php

namespace App\Notifications;

use App\Models\WorkflowTask;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Fires the moment `assigned_to` flips to a new (non-null) user on a
 * WorkflowTask, regardless of the task's current status. Distinct from
 * {@see TaskOpenedNotification}, which fires when the task transitions to
 * `open`. A task can be assigned long before it's ready to work, and the
 * engineer deserves to know the row landed on their queue so they can
 * triage it / object if it's wrong.
 */
class TaskAssignedNotification extends Notification
{
    use Queueable;

    public function __construct(public WorkflowTask $task) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $this->task->loadMissing(['workflow.project.client']);
        $project = $this->task->workflow?->project;
        $client  = $project?->client;

        $statusNote = match ($this->task->status) {
            'open'        => 'Ready to start.',
            'in_progress' => 'Already in progress.',
            'locked'      => "You'll be notified again when it's ready to start.",
            'done'        => 'This task is already marked done.',
            default       => '',
        };

        return [
            'kind'           => 'task_assigned',
            'task_id'        => $this->task->id,
            'task_name'      => $this->task->name,
            'project_id'     => $project?->id,
            'project_name'   => $project?->name,
            'client_name'    => $client?->name,
            'assigned_date'  => optional($this->task->assigned_date)->format('Y-m-d'),
            'expected_hours' => $this->task->expected_hours,
            'workflow_id'    => $this->task->workflow_id,
            'status'         => $this->task->status,
            'message'        => sprintf(
                'You have been assigned %s on %s. %s',
                $this->task->name,
                $project?->name ?? 'a project',
                $statusNote
            ),
        ];
    }
}
