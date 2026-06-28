<?php

use App\Models\Payment;
use App\Models\PaymentAdjustment;
use App\Models\Project;
use App\Models\Subtask;
use App\Models\Tsr;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Models\client as ClientModel;
use App\Services\FactorCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

// ============================================================
// Per-file helpers — match the existing suite style (no factories
// beyond UserFactory; build models with Model::create()).
// ============================================================

function rfAdmin(): User
{
    return User::create([
        'name' => 'Admin', 'email' => 'admin_' . uniqid() . '@x.test',
        'password' => 'x', 'role' => 'admin',
    ]);
}

function rfEngineer(): User
{
    return User::create([
        'name' => 'Eng', 'email' => 'eng_' . uniqid() . '@x.test',
        'password' => 'x', 'role' => 'engineer',
    ]);
}

/** Payment writes are accountant-gated (User::canManagePayments → accountant only). */
function rfAccountant(): User
{
    return User::create([
        'name' => 'Acct', 'email' => 'acct_' . uniqid() . '@x.test',
        'password' => 'x', 'role' => 'accountant',
    ]);
}

/** A bare client + project, no workflow needed for the payment-ledger tests. */
function rfProject(): Project
{
    $client = ClientModel::create(['name' => 'C']);

    return Project::create([
        'client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress',
        'lod' => '300', 'area' => 400, 'priority' => 'standard',
    ]);
}

// ============================================================
// 1 · destroy refuses a RECEIVED (frozen) payment
// ============================================================
test('deleting a received (frozen) payment is rejected (422) and the row survives', function () {
    $acct    = rfAccountant();
    $project = rfProject();

    $payment = Payment::create(['project_id' => $project->id, 'label' => 'Deposit', 'amount' => 1000]);
    $payment->update(['received_at' => now(), 'received_amount' => 1000]);

    $this->actingAs($acct)
        ->deleteJson("/payments/{$payment->id}")
        ->assertStatus(422)
        ->assertJsonStructure(['message']);

    expect(Payment::find($payment->id))->not->toBeNull();
});

// ============================================================
// 2 · destroy refuses a payment that has any adjustment
// ============================================================
test('deleting a payment that has an adjustment is rejected (422); payment + adjustment survive', function () {
    $acct    = rfAccountant();
    $project = rfProject();

    // Unreceived payment so the freeze gate (test 1) is NOT what blocks us —
    // it's the adjustment guard we want to exercise.
    $payment = Payment::create(['project_id' => $project->id, 'label' => 'Phase 1', 'amount' => 2000]);

    $this->actingAs($acct)
        ->postJson("/payments/{$payment->id}/adjustments", [
            'type' => 'discount', 'amount' => 250, 'reason' => 'agreed goodwill discount',
        ])
        ->assertCreated();

    expect($payment->fresh()->received_at)->toBeNull();          // still unreceived
    expect($payment->adjustments()->count())->toBe(1);

    $this->actingAs($acct)
        ->deleteJson("/payments/{$payment->id}")
        ->assertStatus(422)
        ->assertJsonStructure(['message']);

    expect(Payment::find($payment->id))->not->toBeNull();
    expect(PaymentAdjustment::where('payment_id', $payment->id)->count())->toBe(1);
});

// ============================================================
// 3 · destroy STILL allows a clean payment (guards the guard)
// ============================================================
test('deleting a clean payment (no receipt, no adjustments) succeeds and removes the row', function () {
    $acct    = rfAccountant();
    $project = rfProject();

    $payment = Payment::create(['project_id' => $project->id, 'label' => 'Draft', 'amount' => 500]);

    $this->actingAs($acct)
        ->deleteJson("/payments/{$payment->id}")
        ->assertOk()
        ->assertJson(['ok' => true]);

    expect(Payment::find($payment->id))->toBeNull();
});

// ============================================================
// 4 · Project::destroy / Client::destroy refuse when money history exists
// ============================================================
test('deleting a project with a received payment is rejected (422) and rows survive', function () {
    $admin   = rfAdmin();
    $acct    = rfAccountant();
    $project = rfProject();

    $payment = Payment::create(['project_id' => $project->id, 'label' => 'Deposit', 'amount' => 1000]);
    $payment->update(['received_at' => now(), 'received_amount' => 1000]);

    // Project delete is admin/PM gated.
    $this->actingAs($admin)
        ->deleteJson("/projects/{$project->id}")
        ->assertStatus(422)
        ->assertJsonStructure(['message']);

    expect(Project::find($project->id))->not->toBeNull();
    expect(Payment::find($payment->id))->not->toBeNull();
});

test('deleting a client whose project has a received payment is rejected (422) and rows survive', function () {
    $admin   = rfAdmin();
    $project = rfProject();
    $client  = $project->client;

    $payment = Payment::create(['project_id' => $project->id, 'label' => 'Deposit', 'amount' => 1000]);
    $payment->update(['received_at' => now(), 'received_amount' => 1000]);

    $this->actingAs($admin)
        ->deleteJson("/clients/{$client->id}")
        ->assertStatus(422)
        ->assertJsonStructure(['message']);

    expect(ClientModel::find($client->id))->not->toBeNull();
    expect(Project::find($project->id))->not->toBeNull();
    expect(Payment::find($payment->id))->not->toBeNull();
});

// ============================================================
// 5 · Hold → terminal resume must NOT re-open locked tasks;
//     hold → live resume DOES restore them.
// ============================================================

/**
 * Started workflow: task A in_progress (auto-started by start()), task B locked
 * behind it. Holding freezes A to `locked` and snapshots in_progress.
 */
function rfHoldFixture(): array
{
    $client   = ClientModel::create(['name' => 'Acme']);
    $project  = Project::create([
        'client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress',
        'lod' => '300', 'area' => 400, 'priority' => 'standard',
    ]);
    $tsr      = Tsr::create(['name' => 'Design', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'pending']);
    $a = WorkflowTask::create(['workflow_id' => $workflow->id, 'name' => 'A', 'tsr_id' => $tsr->id, 'order' => 0, 'case' => 'Normal']);
    $b = WorkflowTask::create(['workflow_id' => $workflow->id, 'name' => 'B', 'tsr_id' => $tsr->id, 'order' => 1, 'case' => 'Normal']);

    $workflow->refresh()->start();

    return compact('client', 'project', 'workflow', 'a', 'b');
}

test('resuming a held project into a terminal status (done) leaves locked tasks locked', function () {
    $admin = rfAdmin();
    $f     = rfHoldFixture();

    // Hold — A (in_progress) is frozen to locked with a snapshot.
    $this->actingAs($admin)->patchJson("/projects/{$f['project']->id}", [
        'status' => 'hold',
        'hold_reason' => 'Awaiting municipality',
        'hold_until' => Carbon::now()->addDays(7)->toDateString(),
    ])->assertOk();

    expect($f['a']->fresh()->status)->toBe('locked');
    expect($f['a']->fresh()->status_before_hold)->toBe('in_progress');

    // Resume straight into a TERMINAL status — tasks must NOT come back to life.
    $this->actingAs($admin)->patchJson("/projects/{$f['project']->id}", [
        'status' => 'done',
    ])->assertOk();

    $project = $f['project']->fresh();
    expect($project->status)->toBe('done');
    // Hold metadata cleared regardless of target status.
    expect($project->hold_reason)->toBeNull();
    expect($project->hold_until)->toBeNull();

    // Locked task stays locked; the closed project gets no live work.
    expect($f['a']->fresh()->status)->toBe('locked');
});

test('resuming a held project into a live status (in_progress) restores the locked task', function () {
    $admin = rfAdmin();
    $f     = rfHoldFixture();

    $this->actingAs($admin)->patchJson("/projects/{$f['project']->id}", [
        'status' => 'hold',
        'hold_reason' => 'Awaiting municipality',
        'hold_until' => Carbon::now()->addDays(7)->toDateString(),
    ])->assertOk();
    expect($f['a']->fresh()->status)->toBe('locked');

    $this->actingAs($admin)->patchJson("/projects/{$f['project']->id}", [
        'status' => 'in_progress',
    ])->assertOk();

    // Restored to its pre-hold status; snapshot cleared.
    expect($f['a']->fresh()->status)->toBe('in_progress');
    expect($f['a']->fresh()->status_before_hold)->toBeNull();
});

test('resuming a held project into waiting also restores the locked task', function () {
    $admin = rfAdmin();
    $f     = rfHoldFixture();

    $this->actingAs($admin)->patchJson("/projects/{$f['project']->id}", [
        'status' => 'hold',
        'hold_reason' => 'Awaiting municipality',
        'hold_until' => Carbon::now()->addDays(7)->toDateString(),
    ])->assertOk();

    $this->actingAs($admin)->patchJson("/projects/{$f['project']->id}", [
        'status' => 'waiting',
    ])->assertOk();

    expect($f['project']->fresh()->status)->toBe('waiting');
    expect($f['a']->fresh()->status)->toBe('in_progress');
    expect($f['a']->fresh()->status_before_hold)->toBeNull();
});

// ============================================================
// 6 · Mid-workflow task created WITH prerequisites stays locked
//     until the prereq is done.
// ============================================================
test('a mid-workflow task created with an unmet prerequisite stays locked, then opens once the prereq completes', function () {
    $admin = rfAdmin();

    $client   = ClientModel::create(['name' => 'C']);
    $project  = Project::create([
        'client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress',
        'lod' => '300', 'area' => 400, 'priority' => 'standard',
    ]);
    $tsr      = Tsr::create(['name' => 'Design', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'pending']);

    // Entry task that the new task will depend on.
    $gate = WorkflowTask::create([
        'workflow_id' => $workflow->id, 'name' => 'Gate', 'tsr_id' => $tsr->id, 'order' => 0, 'case' => 'Normal',
    ]);
    $workflow->refresh()->start();           // workflow now in_progress, Gate in_progress (NOT done)
    expect($gate->fresh()->status)->toBe('in_progress');

    // Append a new task mid-workflow over HTTP with `gate` as a prerequisite.
    // The created hook's sequential fallback would otherwise auto-open it (its
    // previous-by-order is the live gate) — store()'s relock dance must keep it
    // locked because the explicit prereq isn't done.
    $res = $this->actingAs($admin)->postJson("/workflows/{$workflow->id}/tasks", [
        'name'          => 'Dependent',
        'tsr_id'        => $tsr->id,
        'case'          => 'Normal',
        'order'         => 1,
        'prerequisites' => [$gate->id],
    ])->assertCreated();

    $dependent = WorkflowTask::find($res->json('id'));
    expect($dependent)->not->toBeNull();
    expect($dependent->fresh()->status)->toBe('locked');   // gated, NOT auto-opened

    // Complete the prerequisite → the dependent now opens (leaf auto-starts).
    $this->actingAs($admin)->postJson("/tasks/{$gate->id}/complete")->assertOk();

    expect($gate->fresh()->status)->toBe('done');
    expect($dependent->fresh()->status)->toBe('in_progress');
});

// ============================================================
// 7 · Frozen-field no-op numeric round-trip is allowed; a real change 422s.
// ============================================================
test('a received payment accepts a same-value numeric round-trip but rejects a genuine change', function () {
    $acct    = rfAccountant();
    $project = rfProject();

    $payment = Payment::create(['project_id' => $project->id, 'label' => 'Deposit', 'amount' => 100]);
    $payment->update(['received_at' => now(), 'received_amount' => 100]);

    // Stored as decimal:2 → "100.00". Sending a bare 100 is a no-op, NOT a freeze trip.
    $this->actingAs($acct)
        ->patchJson("/payments/{$payment->id}", ['amount' => 100])
        ->assertOk();
    expect((float) $payment->fresh()->amount)->toBe(100.0);

    // A genuinely different amount is still frozen.
    $this->actingAs($acct)
        ->patchJson("/payments/{$payment->id}", ['amount' => 150])
        ->assertStatus(422)
        ->assertJsonPath('frozen_fields', ['amount']);
    expect((float) $payment->fresh()->amount)->toBe(100.0);
});

// ============================================================
// 8 · actualHoursRawForSubtask is non-zero when parent TSR has
//     actual_hours > 0 but expect_hours = 0 (K = 0).
// ============================================================
test('a subtask of a K=0 phase with a real actual_hours base still scores non-zero actual effort', function () {
    // Touch only factor reads; clear the resolved-factors cache for discipline.
    Cache::forget(\App\Models\FactorSetting::CACHE_KEY);

    $client   = ClientModel::create(['name' => 'C']);
    $project  = Project::create([
        'client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress',
        'lod' => '300', 'area' => 400, 'priority' => 'standard',   // LOD 300 = 1.0, area 400 = 1.0
    ]);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'in_progress']);

    // Phase TSR billed K = 0 (expect_hours 0) but with a real actual_hours base.
    $tsr   = Tsr::create([
        'name' => 'Phase', 'kind' => 'main', 'method' => 'waterfall',
        'expect_hours' => 0, 'actual_hours' => 20, 'case' => 'Normal',
    ]);
    $phase = WorkflowTask::create([
        'workflow_id' => $workflow->id, 'name' => 'Phase', 'tsr_id' => $tsr->id, 'case' => 'Normal', 'status' => 'in_progress',
    ]);
    expect((float) $phase->fresh()->expected_hours)->toBe(0.0);   // K = 0

    // Two ORIGINAL subtasks (no reworked_from_id) → parent actual base splits 1/2.
    $sa = Subtask::create(['task_id' => $phase->id, 'name' => 'Sub A', 'order' => 0, 'status' => 'open']);
    Subtask::create(['task_id' => $phase->id, 'name' => 'Sub B', 'order' => 1, 'status' => 'open']);

    $calc = app(FactorCalculator::class);
    $raw  = $calc->actualHoursRawForSubtask($sa->fresh());

    // parentActualBase (20) / 2 originals × case(Normal=1) × priority(standard=1)
    // × complexity(LOD 300=1 × area 400=1) = 10.
    $expected = 20.0 / 2 * 1.0 * 1.0 * (1.0 * 1.0);

    expect($raw)->toBeGreaterThan(0.0);
    expect($raw)->toBe($expected);
});
