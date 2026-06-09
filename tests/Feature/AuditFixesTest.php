<?php

use App\Models\Payment;
use App\Models\PaymentAdjustment;
use App\Models\Project;
use App\Models\Tsr;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Models\client as ClientModel;
use App\Services\FactorCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function auditProject(string $priority = 'standard', string $lod = '300', int $area = 400): Project
{
    $client = ClientModel::create(['name' => 'C']);
    return Project::create([
        'client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress',
        'lod' => $lod, 'area' => $area, 'priority' => $priority,
    ]);
}

function auditEngineer(): User
{
    return User::create(['name' => 'E', 'email' => 'e' . uniqid() . '@x.test', 'password' => bcrypt('x'), 'role' => 'engineer']);
}

// #10 — switching a task to a zero-hour TSR must recompute K to 0, not keep stale.
test('#10 re-pointing a task to a zero-hour TSR sets K to 0', function () {
    $project = auditProject();
    $wf  = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'in_progress']);
    $eng = auditEngineer();
    $tsrA = Tsr::create(['name' => 'A', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'factor' => 1.0, 'case' => 'Normal']);
    $tsrB = Tsr::create(['name' => 'B', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 0,  'factor' => 1.0, 'case' => 'Normal']);

    $task = WorkflowTask::create(['workflow_id' => $wf->id, 'name' => 'T', 'tsr_id' => $tsrA->id, 'case' => 'Normal', 'assigned_to' => $eng->id, 'assigned_date' => '2026-06-01', 'status' => 'open']);
    expect((float) $task->expected_hours)->toBe(40.0);

    $task->update(['tsr_id' => $tsrB->id]);
    expect((float) $task->fresh()->expected_hours)->toBe(0.0);
});

// #4 — subtask K slices must re-sum exactly to the parent K (largest-remainder).
test('#4 subtask K slices sum exactly to parent K (10/3)', function () {
    $project = auditProject();
    $wf  = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'in_progress']);
    $eng = auditEngineer();
    $main = Tsr::create(['name' => 'Main', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 10, 'factor' => 1.0, 'case' => 'Normal']);
    foreach (['s1', 's2', 's3'] as $n) {
        Tsr::create(['name' => $n, 'kind' => 'subtask', 'parent_tsr_id' => $main->id, 'method' => 'waterfall', 'expect_hours' => 0, 'case' => 'Normal']);
    }

    $task = WorkflowTask::create(['workflow_id' => $wf->id, 'name' => 'T', 'tsr_id' => $main->id, 'case' => 'Normal', 'assigned_to' => $eng->id, 'assigned_date' => '2026-06-01', 'status' => 'open']);

    $subs = $task->subtasks()->get();
    $sum  = round($subs->sum(fn ($s) => (float) $s->expected_hours), 2);
    expect($subs)->toHaveCount(3)
        ->and($sum)->toBe(10.0);   // K = 10×1×1; slices 3.34 + 3.33 + 3.33
});

// #6 — Actual h: raw is unrounded, actualHours rounds it once.
test('#6 actualHours equals round(actualHoursRaw)', function () {
    $project = auditProject('standard', '300', 500); // area 500 → 1.155 complexity
    $wf  = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'in_progress']);
    $eng = auditEngineer();
    $tsr = Tsr::create(['name' => 'A', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'actual_hours' => 8, 'factor' => 1.0, 'case' => 'edit']);
    $task = WorkflowTask::create(['workflow_id' => $wf->id, 'name' => 'T', 'tsr_id' => $tsr->id, 'case' => 'edit', 'assigned_to' => $eng->id, 'assigned_date' => '2026-06-01', 'status' => 'open', 'employee_hours_factor' => 1.333]);

    $f    = app(FactorCalculator::class);
    $task = $task->fresh()->load('workflow.project', 'tsr');
    expect($f->actualHours($task))->toBe(round($f->actualHoursRaw($task), 2));
});

// #5 — due-today is NOT overdue (days 0); yesterday is (days 1). Consistent surfaces.
test('#5 due-today is not overdue; yesterday is', function () {
    $project = auditProject();
    $today = Payment::create(['project_id' => $project->id, 'label' => 'T', 'amount' => 100, 'currency' => 'OMR', 'vat_rate' => 5, 'due_date' => now()->toDateString()]);
    $yest  = Payment::create(['project_id' => $project->id, 'label' => 'Y', 'amount' => 100, 'currency' => 'OMR', 'vat_rate' => 5, 'due_date' => now()->subDay()->toDateString()]);

    expect($today->isOverdue())->toBeFalse()
        ->and($today->daysOverdue())->toBe(0)
        ->and($yest->isOverdue())->toBeTrue()
        ->and($yest->daysOverdue())->toBe(1);
});

// #15 — fully received then fully written-off ledger reads 'paid', not stuck 'partial'.
test('#15 fully-received then fully-written-off ledger reads paid', function () {
    $project = auditProject();
    $p = Payment::create(['project_id' => $project->id, 'label' => 'P', 'amount' => 100, 'currency' => 'OMR', 'vat_rate' => 5, 'received_at' => now()]);
    PaymentAdjustment::create(['payment_id' => $p->id, 'type' => 'write_off', 'amount' => 100, 'reason' => 'bad debt']);

    expect($project->fresh()->financialStatus())->toBe('paid');
});

// #2 — editing a TSR's billed hours cascades K to live tasks built from it.
test('#2 editing TSR expect_hours recomputes K on existing tasks', function () {
    $project = auditProject();
    $wf    = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'in_progress']);
    $admin = User::create(['name' => 'A', 'email' => 'a' . uniqid() . '@x.test', 'password' => bcrypt('x'), 'role' => 'admin']);
    $eng   = auditEngineer();
    $tsr   = Tsr::create(['name' => 'A', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 120, 'factor' => 1.0, 'case' => 'Normal']);
    $task  = WorkflowTask::create(['workflow_id' => $wf->id, 'name' => 'T', 'tsr_id' => $tsr->id, 'case' => 'Normal', 'assigned_to' => $eng->id, 'assigned_date' => '2026-06-01', 'status' => 'open']);
    expect((float) $task->expected_hours)->toBe(120.0);

    $this->actingAs($admin)->patch("/tsrs/{$tsr->id}", ['expect_hours' => 200])->assertOk();

    expect((float) $task->fresh()->expected_hours)->toBe(200.0);
});

test("'accounting' is a selectable TSR method (create + edit accepted)", function () {
    $admin = User::create(['name' => 'A', 'email' => 'a' . uniqid() . '@x.test', 'password' => bcrypt('x'), 'role' => 'admin']);

    // Create a new accounting-method TSR through the controller.
    $res = $this->actingAs($admin)->postJson('/tsrs', [
        'name'         => 'Final Payment',
        'kind'         => 'main',
        'method'       => 'accounting',
        'expect_hours' => 0,
        'case'         => 'Normal',
    ])->assertCreated();

    $id = $res->json('id');
    expect(Tsr::find($id)->method)->toBe('accounting');

    // And re-pointing an existing TSR's method to accounting is accepted too.
    $other = Tsr::create(['name' => 'X', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'factor' => 1.0, 'case' => 'Normal']);
    $this->actingAs($admin)->patchJson("/tsrs/{$other->id}", ['method' => 'accounting'])->assertOk();
    expect($other->fresh()->method)->toBe('accounting');
});
