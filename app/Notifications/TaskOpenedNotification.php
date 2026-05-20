<?php

namespace App\Notifications;

use App\Models\WorkflowTask;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class TaskOpenedNotification extends Notification
{
    use Queueable;

    public function __construct(public WorkflowTask $task) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $project  = $this->task->workflow?->project;
        $client   = $project?->client;

        return [
            'task_id'         => $this->task->id,
            'task_name'       => $this->task->name,
            'project_id'      => $project?->id,
            'project_name'    => $project?->name,
            'client_name'     => $client?->name,
            'assigned_date'   => optional($this->task->assigned_date)->format('Y-m-d'),
            'expected_hours'  => $this->task->expected_hours,
            'workflow_id'     => $this->task->workflow_id,
            'message'         => sprintf(
                '%s is open and waiting for you on %s.',
                $this->task->name,
                $project?->name ?? 'a project'
            ),
        ];
    }
}
