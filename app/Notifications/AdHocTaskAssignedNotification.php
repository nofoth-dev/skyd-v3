<?php

namespace App\Notifications;

use App\Models\AdHocTask;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Fires when an AdHocTask is created with an assignee, or when the
 * `assigned_to` flips to a different non-null user. Ad-hoc work has no
 * scheduler / open lifecycle the way workflow tasks do — the moment it
 * lands on someone's queue they should know.
 */
class AdHocTaskAssignedNotification extends Notification
{
    use Queueable;

    public function __construct(public AdHocTask $task) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'kind'           => 'adhoc_assigned',
            'task_id'        => $this->task->id,
            'task_name'      => $this->task->name,
            'description'    => $this->task->description,
            'client_hours'   => $this->task->client_hours,
            'actual_hours'   => $this->task->actual_hours,
            'kpi_point'      => $this->task->kpi_point,
            'assigned_date'  => optional($this->task->assigned_date)->format('Y-m-d'),
            'status'         => $this->task->status,
            'is_adhoc'       => true,
            'message'        => sprintf(
                'You have been assigned a new ad-hoc task: %s.',
                $this->task->name
            ),
        ];
    }
}
