<?php

namespace App\Notifications;

use App\Models\TaskCaseRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class CaseRequestDecidedNotification extends Notification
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
        $approved = $this->request->status === 'approved';

        return [
            'kind'         => 'case_request_decided',
            'request_id'   => $this->request->id,
            'task_id'      => $task?->id,
            'task_name'    => $task?->name,
            'project_id'   => $project?->id,
            'project_name' => $project?->name,
            'status'       => $this->request->status,
            'to_case'      => $this->request->to_case,
            'reviewer'     => $this->request->reviewer?->name,
            'review_note'  => $this->request->review_note,
            'message'      => $approved
                ? sprintf('%s approved your "%s" request on %s.',
                    $this->request->reviewer?->name ?? 'A reviewer',
                    $this->request->to_case,
                    $task?->name ?? 'a task')
                : sprintf('%s rejected your "%s" request on %s.',
                    $this->request->reviewer?->name ?? 'A reviewer',
                    $this->request->to_case,
                    $task?->name ?? 'a task'),
        ];
    }
}
