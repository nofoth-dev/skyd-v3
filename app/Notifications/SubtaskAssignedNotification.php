<?php

namespace App\Notifications;

use App\Models\Subtask;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Fires when a Subtask's `assigned_to` flips to a new (non-null) user.
 * Mirrors {@see TaskAssignedNotification} but for the subtask layer —
 * subtasks can be assigned to different engineers than their parent
 * phase, so each engineer needs their own ping.
 */
class SubtaskAssignedNotification extends Notification
{
    use Queueable;

    public function __construct(public Subtask $subtask) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $this->subtask->loadMissing(['parent.workflow.project.client']);
        $main    = $this->subtask->parent;
        $project = $main?->workflow?->project;
        $client  = $project?->client;

        $statusNote = match ($this->subtask->status) {
            'open'        => 'Ready to start.',
            'in_progress' => 'Already in progress.',
            'locked'      => "You'll be notified again when it's ready to start.",
            'done'        => 'This subtask is already marked done.',
            default       => '',
        };

        return [
            'kind'           => 'subtask_assigned',
            'task_id'        => $this->subtask->id,
            'task_name'      => $this->subtask->name,
            'parent_name'    => $main?->name,
            'project_id'     => $project?->id,
            'project_name'   => $project?->name,
            'client_name'    => $client?->name,
            'assigned_date'  => optional($this->subtask->assigned_date)->format('Y-m-d'),
            'expected_hours' => $this->subtask->expected_hours,
            'workflow_id'    => $main?->workflow_id,
            'status'         => $this->subtask->status,
            'is_subtask'     => true,
            'message'        => sprintf(
                'You have been assigned the subtask "%s" (under %s) on %s. %s',
                $this->subtask->name,
                $main?->name ?? 'a phase',
                $project?->name ?? 'a project',
                $statusNote
            ),
        ];
    }
}
