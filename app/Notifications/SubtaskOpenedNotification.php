<?php

namespace App\Notifications;

use App\Models\Subtask;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class SubtaskOpenedNotification extends Notification
{
    use Queueable;

    public function __construct(public Subtask $subtask) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $this->subtask->loadMissing('parent.workflow.project.client');
        $main    = $this->subtask->parent;
        $project = $main?->workflow?->project;
        $client  = $project?->client;

        return [
            'task_id'        => $this->subtask->id,
            'task_name'      => $this->subtask->name,
            'parent_name'    => $main?->name,
            'project_id'     => $project?->id,
            'project_name'   => $project?->name,
            'client_name'    => $client?->name,
            'assigned_date'  => optional($this->subtask->assigned_date)->format('Y-m-d'),
            'expected_hours' => $this->subtask->expected_hours,
            'workflow_id'    => $main?->workflow_id,
            'is_subtask'     => true,
            'message'        => sprintf(
                'Subtask %s (under %s) is open and waiting for you on %s.',
                $this->subtask->name,
                $main?->name ?? 'a phase',
                $project?->name ?? 'a project'
            ),
        ];
    }
}
