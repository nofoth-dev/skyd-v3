<?php

namespace App\Notifications;

use App\Models\Project;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Fires when a project's `hold_until` deadline has lapsed and the project is
 * still on `hold`. Pings every admin/PM so they decide what's next — resume
 * the project (back to in_progress) or extend the hold with a new deadline.
 * Sent once per hold window: the daily `holds:notify-expired` command stamps
 * `hold_notified_at` after sending so it doesn't repeat every run.
 *
 * kind: project_hold_expired → routes the bell to /crm, where status lives.
 */
class ProjectHoldExpiredNotification extends Notification
{
    use Queueable;

    public function __construct(public Project $project) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $client = $this->project->client;

        return [
            'kind'         => 'project_hold_expired',
            'project_id'   => $this->project->id,
            'project_name' => $this->project->name,
            'client_name'  => $client?->name,
            'hold_reason'  => $this->project->hold_reason,
            'hold_until'   => optional($this->project->hold_until)->format('Y-m-d'),
            'message'      => sprintf(
                'Hold on "%s" ended %s (reason: %s). Resume the project or extend the hold.',
                $this->project->name,
                optional($this->project->hold_until)->format('Y-m-d') ?? 'recently',
                $this->project->hold_reason ?: '—'
            ),
        ];
    }
}
