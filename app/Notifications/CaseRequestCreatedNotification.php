<?php

namespace App\Notifications;

use App\Models\TaskCaseRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class CaseRequestCreatedNotification extends Notification
{
    use Queueable;

    public function __construct(public TaskCaseRequest $request) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $task    = $this->request->task;
        $project = $task?->workflow?->project;

        return [
            'kind'         => 'case_request_created',
            'request_id'   => $this->request->id,
            'task_id'      => $task?->id,
            'task_name'    => $task?->name,
            'project_id'   => $project?->id,
            'project_name' => $project?->name,
            'from_case'    => $this->request->from_case,
            'to_case'      => $this->request->to_case,
            'reason'       => $this->request->reason,
            'requested_by' => $this->request->requester?->name,
            'message'      => sprintf(
                '%s requested case "%s" on %s. Pending review.',
                $this->request->requester?->name ?? 'Someone',
                $this->request->to_case,
                $task?->name ?? 'a task'
            ),
        ];
    }
}
