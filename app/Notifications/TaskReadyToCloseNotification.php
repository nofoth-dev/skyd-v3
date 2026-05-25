<?php

namespace App\Notifications;

use App\Models\WorkflowTask;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Fires when the assignee (or, for payment tasks, the accountant via the
 * carve-out) flips `employee_status` to 'done' but the task's workflow
 * `status` is still 'open' / 'in_progress'. Pings every admin/PM so they
 * know there's a task waiting on their "Mark phase done" click — without
 * this the work would sit in a half-done state forever, blocking whatever
 * comes after it in the DAG cascade.
 *
 * kind: task_ready_to_close → routes to the project detail page.
 */
class TaskReadyToCloseNotification extends Notification
{
    use Queueable;

    public function __construct(public WorkflowTask $task) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $project = $this->task->workflow?->project;
        $client  = $project?->client;

        return [
            'kind'         => 'task_ready_to_close',
            'task_id'      => $this->task->id,
            'task_name'    => $this->task->name,
            'project_id'   => $project?->id,
            'project_name' => $project?->name,
            'client_name'  => $client?->name,
            'workflow_id'  => $this->task->workflow_id,
            'message'      => sprintf(
                '%s — employee marked done. Open the project and click "Mark phase done" to advance the workflow.',
                $this->task->name
            ),
        ];
    }
}
