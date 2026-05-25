<?php

namespace App\Notifications;

use App\Models\WorkflowTask;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Fires when a payment-tied workflow task transitions to `open` —
 * i.e. an instalment is due for the accountant to chase. Sent to every
 * user with canManagePayments() so the accountant (and PM/admin for
 * oversight) sees it in their bell.
 *
 * `kind: payment_ready` routes the bell to /payments-page so the
 * accountant can record the receipt when the money lands. The engineer
 * who's nominally assigned the task still gets the normal
 * TaskOpenedNotification — this is a separate, additional ping for the
 * money-tracking side.
 */
class PaymentTaskOpenedNotification extends Notification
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
            'kind'            => 'payment_ready',
            'task_id'         => $this->task->id,
            'task_name'       => $this->task->name,
            'project_id'      => $project?->id,
            'project_name'    => $project?->name,
            'client_name'     => $client?->name,
            'workflow_id'     => $this->task->workflow_id,
            'message'         => sprintf(
                '%s is due on %s — follow up and record the payment when it lands.',
                $this->task->name,
                $project?->name ?? 'a project'
            ),
        ];
    }
}
