<?php

namespace App\Notifications;

use App\Models\Project;
use Illuminate\Bus\Queueable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;

/**
 * Recurring nudge: an open task (or its open subtask) has sat awaiting an
 * admin/PM decision for a full coordination cycle. Pings every admin/PM and
 * repeats every `notification_cycle` days — the `coordination:notify-cycles`
 * command re-anchors `coordination_notified_at` after each send — until the
 * task is approved, edited or redesigned.
 *
 * kind: coordination_cycle_due → routes the bell to /coordination.
 */
class CoordinationCycleDueNotification extends Notification
{
    use Queueable;

    public function __construct(
        public Model $unit,
        public bool $isSubtask,
        public Project $project,
        public int $cycle,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $taskName = $this->unit->tsr?->name ?? $this->unit->name;

        return [
            'kind'         => 'coordination_cycle_due',
            'project_id'   => $this->project->id,
            'project_name' => $this->project->name,
            'client_name'  => $this->project->client?->name,
            'task_name'    => $taskName,
            'is_subtask'   => $this->isSubtask,
            'cycle'        => $this->cycle,
            'message'      => sprintf(
                '"%s" on "%s" is still open after %dd — approve, edit, or redesign it.',
                $taskName,
                $this->project->name,
                $this->cycle,
            ),
        ];
    }
}
