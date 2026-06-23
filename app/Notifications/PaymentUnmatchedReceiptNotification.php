<?php

namespace App\Notifications;

use App\Models\Payment;
use App\Models\Project;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Safety net for the receipt → milestone auto-close (Payment::closeMatchingFinancialTask).
 *
 * Fires when an instalment is recorded received but the auto-close could NOT
 * settle a phase even though the project still has an open financial milestone:
 *   - the payment label didn't match any open financial task's TSR name, or
 *   - the label matched more than one (ambiguous → deferred to manual closure).
 *
 * Without this ping the milestone would sit open-but-hidden on the coordination
 * board (it's assigned to the accountant with employee_status != done), and the
 * project would stall silently — exactly the bug the auto-close set out to kill.
 *
 * Sent to the accountant + admin/PM. `kind: payment_unmatched` routes the bell
 * to /projects-page/{project_id}, where "Mark phase done" closes the milestone.
 */
class PaymentUnmatchedReceiptNotification extends Notification
{
    use Queueable;

    public function __construct(public Payment $payment, public Project $project) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'kind'          => 'payment_unmatched',
            'payment_id'    => $this->payment->id,
            'payment_label' => $this->payment->label,
            'amount'        => (float) $this->payment->amount,
            'currency'      => $this->payment->currency ?? 'OMR',
            'project_id'    => $this->project->id,
            'project_name'  => $this->project->name,
            'client_name'   => $this->project->client?->name,
            'message'       => sprintf(
                "Payment '%s' (%s %s) was received but didn't auto-match an open milestone on %s — close the milestone manually.",
                $this->payment->label,
                $this->payment->currency ?? 'OMR',
                rtrim(rtrim(number_format((float) $this->payment->amount, 3, '.', ''), '0'), '.'),
                $this->project->name
            ),
        ];
    }
}
