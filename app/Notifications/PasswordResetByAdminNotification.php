<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Sent to a user when an admin resets their password from /employees.
 * Important: never include the new password itself in the payload —
 * notification rows are stored in the DB and could leak. The user just
 * learns "your password changed, here's who did it and when" so they
 * can flag it if they didn't authorise the change.
 */
class PasswordResetByAdminNotification extends Notification
{
    use Queueable;

    public function __construct(public ?User $admin) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'kind'       => 'password_reset',
            'admin_id'   => $this->admin?->id,
            'admin_name' => $this->admin?->name ?? 'an administrator',
            'message'    => sprintf(
                'Your password was reset by %s. If you did not request this, contact support immediately.',
                $this->admin?->name ?? 'an administrator'
            ),
        ];
    }
}
