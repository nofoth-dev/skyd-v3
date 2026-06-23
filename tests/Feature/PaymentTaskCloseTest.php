<?php

use App\Models\Payment;
use App\Models\Project;
use App\Models\Tsr;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Models\client as ClientModel;
use App\Notifications\PaymentUnmatchedReceiptNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

/**
 * Item 3 fix — recording a payment received auto-closes the matching open
 * financial workflow task (the milestone the accountant was chasing) so the
 * project advances without a separate manual "Mark phase done". Matching is
 * conservative (normalized name equality); it must never break the money write.
 */
function paymentScenario(array $opts = []): array
{
    $financeLabel = $opts['finance_name'] ?? '2nd Payment';

    // An accountant must exist so WorkflowTask::created auto-assigns the
    // accounting milestone (and so the role-fit gate is satisfied).
    User::firstOrCreate(
        ['email' => 'acct@x.test'],
        ['name' => 'Acct', 'password' => 'x', 'role' => 'accountant']
    );

    $client  = ClientModel::create(['name' => 'C']);
    $project = Project::create([
        'client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress',
        'lod' => '300', 'area' => 400, 'priority' => 'standard',
    ]);
    // Mirror production: a workflow is born `pending`, its tasks are added,
    // then start() flips it live and opens the entry tasks. Creating it
    // already in_progress would skip start() and leave the entry task locked.
    $workflow = Workflow::create([
        'project_id' => $project->id, 'name' => 'W', 'status' => 'pending',
    ]);

    $financeTsr = Tsr::create([
        'name' => $financeLabel, 'kind' => 'main', 'method' => 'accounting',
        'expect_hours' => 8, 'case' => 'Normal',
    ]);
    $designTsr = Tsr::create([
        'name' => 'Design', 'kind' => 'main', 'method' => 'waterfall',
        'expect_hours' => 40, 'case' => 'Normal',
    ]);

    $finance = WorkflowTask::create([
        'workflow_id' => $workflow->id, 'name' => $financeLabel, 'status' => 'locked',
        'tsr_id' => $financeTsr->id, 'case' => 'Normal', 'order' => 1,
        'assigned_date' => '2026-05-04',
    ]);
    $next = WorkflowTask::create([
        'workflow_id' => $workflow->id, 'name' => 'Design', 'status' => 'locked',
        'tsr_id' => $designTsr->id, 'case' => 'Normal', 'order' => 2,
        'assigned_date' => '2026-05-05',
    ]);

    $workflow->start();

    return compact('client', 'project', 'workflow', 'finance', 'next');
}

test('marking a payment received closes the matching open financial task and opens the next', function () {
    $s = paymentScenario();

    // The accounting milestone auto-opened on creation; the next phase is locked.
    expect(in_array($s['finance']->fresh()->status, ['open', 'in_progress'], true))->toBeTrue();
    expect($s['next']->fresh()->status)->toBe('locked');

    $payment = Payment::create([
        'project_id' => $s['project']->id, 'label' => '2nd payment', 'amount' => 1000,
    ]);
    $payment->update(['received_at' => now(), 'received_amount' => 1000]);

    expect($s['finance']->fresh()->status)->toBe('done');
    expect($s['finance']->fresh()->employee_status)->toBe('done');
    // Sequential cascade advanced: the next leaf opens and auto-starts.
    expect($s['next']->fresh()->status)->toBe('in_progress');
});

test('label match is case- and whitespace-insensitive', function () {
    $s = paymentScenario();

    Payment::create(['project_id' => $s['project']->id, 'label' => '  2ND   PAYMENT ', 'amount' => 500])
        ->update(['received_at' => now()]);

    expect($s['finance']->fresh()->status)->toBe('done');
});

test('a non-matching label closes nothing (no wrong-phase guess)', function () {
    $s = paymentScenario();

    Payment::create(['project_id' => $s['project']->id, 'label' => 'Random office fee', 'amount' => 500])
        ->update(['received_at' => now()]);

    expect(in_array($s['finance']->fresh()->status, ['open', 'in_progress'], true))->toBeTrue();
    expect($s['next']->fresh()->status)->toBe('locked');
});

test('a held project still records the receipt but never advances the workflow', function () {
    $s = paymentScenario();

    // Freeze the project at the DB level (a direct query update sidesteps the
    // saving hook + stale-instance dirtiness; the guard reads status fresh).
    Project::whereKey($s['project']->id)->update(['status' => 'hold']);

    $payment = Payment::create(['project_id' => $s['project']->id, 'label' => '2nd payment', 'amount' => 1000]);
    $payment->update(['received_at' => now()]); // must NOT throw

    expect($payment->fresh()->received_at)->not->toBeNull();           // money write stands
    expect($s['finance']->fresh()->status)->not->toBe('done');         // phase untouched
});

test('clearing received_at (un-receiving) never re-opens a closed phase', function () {
    $s = paymentScenario();

    $payment = Payment::create(['project_id' => $s['project']->id, 'label' => '2nd payment', 'amount' => 1000]);
    $payment->update(['received_at' => now()]);
    expect($s['finance']->fresh()->status)->toBe('done');

    // Reverse the receipt — the workflow must stay advanced, not rewind.
    $payment->update(['received_at' => null]);
    expect($s['finance']->fresh()->status)->toBe('done');
    expect($s['next']->fresh()->status)->toBe('in_progress');
});

test('re-marking an already-received payment is a no-op (idempotent)', function () {
    $s = paymentScenario();

    $payment = Payment::create(['project_id' => $s['project']->id, 'label' => '2nd payment', 'amount' => 1000]);
    $payment->update(['received_at' => now()]);
    $completedAt = $s['finance']->fresh()->completed_at;

    // Touch a non-receipt field — the hook must not re-fire / re-complete.
    $payment->update(['notes' => 'second touch']);
    expect($s['finance']->fresh()->completed_at?->toIso8601String())->toBe($completedAt?->toIso8601String());
});

test('marking received via the markReceived endpoint also closes the milestone', function () {
    $s = paymentScenario();
    // mark-received is accountant-gated (canManagePayments).
    $acct = User::where('email', 'acct@x.test')->first();

    $payment = Payment::create(['project_id' => $s['project']->id, 'label' => '2nd payment', 'amount' => 1000]);

    $this->actingAs($acct)
        ->postJson("/payments/{$payment->id}/mark-received")
        ->assertOk();

    expect($s['finance']->fresh()->status)->toBe('done');
    expect($s['next']->fresh()->status)->toBe('in_progress');
});

test('a PARTIAL receipt does not close the milestone (phase stays open)', function () {
    $s = paymentScenario();

    // received_amount (500) < amount (1000) — a first-class partial state.
    Payment::create(['project_id' => $s['project']->id, 'label' => '2nd payment', 'amount' => 1000])
        ->update(['received_at' => now(), 'received_amount' => 500]);

    expect(in_array($s['finance']->fresh()->status, ['open', 'in_progress'], true))->toBeTrue();
    expect($s['next']->fresh()->status)->toBe('locked');
});

test('an ambiguous label (>1 matching open financial task) closes NONE', function () {
    $s = paymentScenario();

    // Forge a second open financial task sharing the milestone name. Force it
    // live directly (the sequential gate would otherwise keep it locked) to
    // simulate the rework / re-applied-template duplicate the guard defends.
    $dupTsr = Tsr::create([
        'name' => '2nd Payment', 'kind' => 'main', 'method' => 'accounting',
        'expect_hours' => 8, 'case' => 'Normal',
    ]);
    $dup = WorkflowTask::create([
        'workflow_id' => $s['workflow']->id, 'name' => '2nd Payment', 'status' => 'locked',
        'tsr_id' => $dupTsr->id, 'case' => 'Normal', 'order' => 3, 'assigned_date' => '2026-05-06',
    ]);
    $dup->status = 'in_progress';
    $dup->saveQuietly();

    Payment::create(['project_id' => $s['project']->id, 'label' => '2nd payment', 'amount' => 1000])
        ->update(['received_at' => now()]);

    // Both stay open — ambiguity defers to manual closure, no wrong-phase guess.
    expect($s['finance']->fresh()->status)->not->toBe('done');
    expect($dup->fresh()->status)->not->toBe('done');
});

test('money-bearing fields stay frozen after the receipt auto-closes the phase', function () {
    $s = paymentScenario();
    $acct = User::where('email', 'acct@x.test')->first();

    $payment = Payment::create(['project_id' => $s['project']->id, 'label' => '2nd payment', 'amount' => 1000]);
    $payment->update(['received_at' => now(), 'received_amount' => 1000]);
    expect($s['finance']->fresh()->status)->toBe('done');

    // The auto-close hook never writes the Payment row, so the frozen-field
    // gate is untouched: editing a money field after receipt still 422s.
    $this->actingAs($acct)
        ->patchJson("/payments/{$payment->id}", ['amount' => 1500])
        ->assertStatus(422)
        ->assertJsonPath('frozen_fields', ['amount']);

    expect($s['finance']->fresh()->status)->toBe('done'); // phase unaffected
});

// ============================================================
// Safety net — a receipt that can't auto-close a milestone still
// surfaces (notification), so nothing stalls silently (item 3 gap).
// ============================================================
test('an unmatched label with an open milestone pings accountant + managers', function () {
    Notification::fake();
    $s = paymentScenario(); // open accounting milestone "2nd Payment" exists

    // Label the accountant typed doesn't match the TSR name.
    Payment::create(['project_id' => $s['project']->id, 'label' => 'Final 50 percent', 'amount' => 1000])
        ->update(['received_at' => now()]);

    expect(in_array($s['finance']->fresh()->status, ['open', 'in_progress'], true))->toBeTrue(); // not closed
    Notification::assertSentTo(
        User::where('email', 'acct@x.test')->first(),
        PaymentUnmatchedReceiptNotification::class
    );
});

test('an ambiguous match also pings (deferred to manual closure)', function () {
    Notification::fake();
    $s = paymentScenario();

    $dupTsr = Tsr::create(['name' => '2nd Payment', 'kind' => 'main', 'method' => 'accounting', 'expect_hours' => 8, 'case' => 'Normal']);
    $dup = WorkflowTask::create([
        'workflow_id' => $s['workflow']->id, 'name' => '2nd Payment', 'status' => 'locked',
        'tsr_id' => $dupTsr->id, 'case' => 'Normal', 'order' => 3, 'assigned_date' => '2026-05-06',
    ]);
    $dup->status = 'in_progress';
    $dup->saveQuietly();

    Payment::create(['project_id' => $s['project']->id, 'label' => '2nd payment', 'amount' => 1000])
        ->update(['received_at' => now()]);

    Notification::assertSentTo(User::where('email', 'acct@x.test')->first(), PaymentUnmatchedReceiptNotification::class);
});

test('a plain ad-hoc receipt (no open financial milestone) pings nobody', function () {
    Notification::fake();
    $s = paymentScenario();

    // Close the only milestone first so no open financial task remains.
    Payment::create(['project_id' => $s['project']->id, 'label' => '2nd payment', 'amount' => 1000])
        ->update(['received_at' => now()]);
    expect($s['finance']->fresh()->status)->toBe('done');

    // A second, unrelated receipt with no milestone left to chase → no
    // unmatched ping (cascade notifications from the first close are expected).
    Payment::create(['project_id' => $s['project']->id, 'label' => 'Misc reimbursement', 'amount' => 50])
        ->update(['received_at' => now()]);

    Notification::assertNotSentTo(
        User::where('email', 'acct@x.test')->first(),
        PaymentUnmatchedReceiptNotification::class
    );
});

test('a matched receipt that auto-closes sends no unmatched ping', function () {
    Notification::fake();
    $s = paymentScenario();

    Payment::create(['project_id' => $s['project']->id, 'label' => '2nd payment', 'amount' => 1000])
        ->update(['received_at' => now()]);

    expect($s['finance']->fresh()->status)->toBe('done');
    Notification::assertNotSentTo(
        User::where('email', 'acct@x.test')->first(),
        PaymentUnmatchedReceiptNotification::class
    );
});
