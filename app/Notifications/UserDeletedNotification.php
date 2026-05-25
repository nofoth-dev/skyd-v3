<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Sent to every OTHER admin/PM when a user is deleted, listing the tasks
 * that just became unassigned (workflow_tasks.assigned_to is nullOnDelete).
 * Without this, admins discover the orphaned queue only when an engineer
 * fails to deliver something nobody's owning anymore.
 */
class UserDeletedNotification extends Notification
{
    use Queueable;

    public function __construct(
        public string $deletedUserName,
        public ?string $deletedByName,
        public int $orphanedTaskCount,
        public int $orphanedSubtaskCount,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $parts = [];
        if ($this->orphanedTaskCount > 0) {
            $parts[] = "{$this->orphanedTaskCount} task" . ($this->orphanedTaskCount === 1 ? '' : 's');
        }
        if ($this->orphanedSubtaskCount > 0) {
            $parts[] = "{$this->orphanedSubtaskCount} subtask" . ($this->orphanedSubtaskCount === 1 ? '' : 's');
        }
        $orphans = empty($parts) ? 'no open work' : implode(' + ', $parts) . ' unassigned';

        return [
            'kind'              => 'user_deleted',
            'deleted_user_name' => $this->deletedUserName,
            'deleted_by'        => $this->deletedByName,
            'orphan_tasks'      => $this->orphanedTaskCount,
            'orphan_subtasks'   => $this->orphanedSubtaskCount,
            'message'           => sprintf(
                '%s deleted user "%s" — %s. Reassign on /sheet (filter by — Unassigned —).',
                $this->deletedByName ?? 'An admin',
                $this->deletedUserName,
                $orphans
            ),
        ];
    }
}
