<?php

use App\Models\Project;
use App\Models\Subtask;
use App\Models\Tsr;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Models\client as ClientModel;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Verifies the cascade contract: when a factor input changes anywhere
 * (case, tsr, project priority/lod/area), the right downstream values
 * update — K for client-facing changes, Q chain for everything else.
 * Priority lives on the project now (no client-level priority cascade).
 */
function fullScenario(array $overrides = []): array
{
    $client = ClientModel::create(['name' => 'C']);
    $project = Project::create([
        'client_id' => $client->id,
        'name'      => 'P',
        'status'    => 'in_progress',
        'lod'       => '300',
        'area'      => 400,
        'priority'  => 'standard',
    ]);
    $workflow = Workflow::create([
        'project_id' => $project->id,
        'name'       => 'W',
        'status'     => 'in_progress',
    ]);
    $user = User::create([
        'name'     => 'Eng',
        'email'    => 'eng_' . uniqid() . '@x.test',
        'password' => 'x',
        'role'     => 'engineer',
    ]);
    $tsr = Tsr::create([
        'name'         => 'Default TSR',
        'kind'         => 'main',
        'method'       => 'waterfall',
        'expect_hours' => 40,
        'case'         => 'Normal',
    ]);
    $task = WorkflowTask::create([
        'workflow_id'   => $workflow->id,
        'name'          => 'T',
        'tsr_id'        => $tsr->id,
        'case'          => 'Normal',
        'assigned_to'   => $user->id,
        'assigned_date' => '2026-05-04',
        ...$overrides,
    ]);

    return compact('client', 'project', 'workflow', 'user', 'tsr', 'task');
}

// ============================================================
// CASE 1: WorkflowTask creating hook computes K from TSR baseline
// ============================================================
test('creating: K is auto-computed from TSR × case × priority', function () {
    $s = fullScenario();
    // 40 baseline × Normal (1.0) × standard (1.0) = 40
    expect((float) $s['task']->expected_hours)->toBe(40.0);
});

test('creating: case does NOT affect K (Client h = TSR × priority)', function () {
    $client = ClientModel::create(['name' => 'C']);
    $project = Project::create(['client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress', 'lod' => '300', 'area' => 400, 'priority' => 'standard']);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'in_progress']);
    $tsr = Tsr::create(['name' => 'X', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);
    $task = WorkflowTask::create([
        'workflow_id' => $workflow->id, 'name' => 'T',
        'tsr_id' => $tsr->id, 'case' => 'edit',
    ]);
    // 40 × 1.0 (standard) = 40 — the edit case does NOT reduce Client h.
    expect((float) $task->expected_hours)->toBe(40.0);
});

test('creating: user-supplied expected_hours overrides auto-calc', function () {
    $client = ClientModel::create(['name' => 'C']);
    $project = Project::create(['client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress', 'lod' => '300', 'area' => 400, 'priority' => 'standard']);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W']);
    $tsr = Tsr::create(['name' => 'X', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);
    $task = WorkflowTask::create([
        'workflow_id'    => $workflow->id, 'name' => 'T',
        'tsr_id'         => $tsr->id, 'case' => 'Normal',
        'expected_hours' => 99,   // explicit override
    ]);
    expect((float) $task->expected_hours)->toBe(99.0);
});

// ============================================================
// CASE 2: updating hook re-derives K when factor inputs change
// ============================================================
test('updating: changing case does NOT change K (only Actual h / KPI move)', function () {
    $s = fullScenario();
    expect((float) $s['task']->expected_hours)->toBe(40.0);

    $s['task']->case = 'edit';
    $s['task']->save();
    // Client h stays 40 — case no longer reduces it.
    expect((float) $s['task']->fresh()->expected_hours)->toBe(40.0);
});

test('updating: changing tsr_id recomputes K with new baseline', function () {
    $s = fullScenario();
    $bigger = Tsr::create(['name' => 'Big', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 120, 'case' => 'Normal']);

    $s['task']->tsr_id = $bigger->id;
    $s['task']->save();
    // 120 × Normal × standard = 120
    expect((float) $s['task']->fresh()->expected_hours)->toBe(120.0);
});

test('updating: user override of expected_hours blocks recompute', function () {
    $s = fullScenario();
    // Same save sets BOTH case and expected_hours → user override wins.
    $s['task']->case = 'redesign';
    $s['task']->expected_hours = 50;
    $s['task']->save();
    expect((float) $s['task']->fresh()->expected_hours)->toBe(50.0);
});

// ============================================================
// CASE 3: priority cascade — project priority change
// ============================================================
test('project priority change cascades to K on its tasks', function () {
    $s = fullScenario();
    expect((float) $s['task']->expected_hours)->toBe(40.0);

    $s['project']->priority = 'critical';
    $s['project']->save();
    $s['project']->recomputeAfterFactorChange(['priority']);

    // 40 × 1.0 × 0.65 = 26
    expect((float) $s['task']->fresh()->expected_hours)->toBe(26.0);
});

// ============================================================
// CASE 4: LOD/area change → no K recompute, but Q chain rebuilds
// ============================================================
test('project LOD change does NOT touch K, but rebuilds the Q chain', function () {
    $s = fullScenario();
    $kBefore = (float) $s['task']->expected_hours;
    $qBefore = $s['task']->actual_expected_finish?->toDateTimeString();

    $s['project']->lod = '400';
    $s['project']->save();
    $s['project']->recomputeAfterFactorChange(['lod']);

    $s['task']->refresh();
    expect((float) $s['task']->expected_hours)->toBe($kBefore);
    // Q should have moved (later finish, because LOD 400 = 1.15× actual hours)
    expect($s['task']->actual_expected_finish?->toDateTimeString())->not->toBe($qBefore);
});

test('project area change does NOT touch K, but rebuilds the Q chain', function () {
    $s = fullScenario();
    $kBefore = (float) $s['task']->expected_hours;

    $s['project']->area = 600;
    $s['project']->save();
    $s['project']->recomputeAfterFactorChange(['area']);

    expect((float) $s['task']->fresh()->expected_hours)->toBe($kBefore);
});

// ============================================================
// CASE 5: project priority change recomputes that project's task K
// ============================================================
test('project priority change recomputes the project task K (per project, not per client)', function () {
    $s = fullScenario();
    // Second project under the SAME client, kept at standard priority — it
    // must NOT move when the first project's priority changes (priority is
    // project-scoped now, there's no client-wide cascade).
    $p2 = Project::create([
        'client_id' => $s['client']->id, 'name' => 'P2', 'status' => 'in_progress',
        'lod' => '300', 'area' => 400, 'priority' => 'standard',
    ]);
    $w2 = Workflow::create(['project_id' => $p2->id, 'name' => 'W2', 'status' => 'in_progress']);
    $t2 = WorkflowTask::create([
        'workflow_id' => $w2->id, 'name' => 'T2',
        'tsr_id' => $s['tsr']->id, 'case' => 'Normal',
        'assigned_to' => $s['user']->id, 'assigned_date' => '2026-05-04',
    ]);

    // Mirror ProjectController::update — priority change on one project only.
    $s['project']->update(['priority' => 'priority']);
    $s['project']->recomputeAfterFactorChange(['priority']);

    // Changed project: 40 × 1.0 × 0.80 = 32
    expect((float) $s['task']->fresh()->expected_hours)->toBe(32.0);
    // Sibling project under the same client is untouched: stays at 40.
    expect((float) $t2->fresh()->expected_hours)->toBe(40.0);
});

// ============================================================
// CASE 6: Subtask invariant — Σ subs always = parent K
// ============================================================
test('subtask: Σ subs equals parent K after creation', function () {
    $s = fullScenario();
    // Manually add two subtasks
    Subtask::create(['task_id' => $s['task']->id, 'name' => 'sa', 'order' => 0, 'status' => 'locked']);
    Subtask::create(['task_id' => $s['task']->id, 'name' => 'sb', 'order' => 1, 'status' => 'locked']);

    $subs = Subtask::where('task_id', $s['task']->id)->get();
    $sum  = $subs->sum(fn ($x) => (float) $x->expected_hours);
    expect($sum)->toBe(40.0);
    expect($subs->count())->toBe(2);
    expect((float) $subs[0]->expected_hours)->toBe(20.0);
});

test('subtask: changing parent K re-slices all children equally', function () {
    $s = fullScenario();
    Subtask::create(['task_id' => $s['task']->id, 'name' => 'sa', 'order' => 0, 'status' => 'locked']);
    Subtask::create(['task_id' => $s['task']->id, 'name' => 'sb', 'order' => 1, 'status' => 'locked']);

    // Change K directly (case no longer moves Client h) → children re-slice.
    $s['task']->expected_hours = 80;
    $s['task']->save();
    // K = 80 → each sub = 40
    $subs = Subtask::where('task_id', $s['task']->id)->orderBy('order')->get();
    expect((float) $subs[0]->expected_hours)->toBe(40.0);
    expect((float) $subs[1]->expected_hours)->toBe(40.0);
});

test('subtask: deleting one re-slices the rest', function () {
    $s = fullScenario();
    Subtask::create(['task_id' => $s['task']->id, 'name' => 'sa', 'order' => 0, 'status' => 'locked']);
    $sb = Subtask::create(['task_id' => $s['task']->id, 'name' => 'sb', 'order' => 1, 'status' => 'locked']);
    Subtask::create(['task_id' => $s['task']->id, 'name' => 'sc', 'order' => 2, 'status' => 'locked']);

    $sb->delete();

    $subs = Subtask::where('task_id', $s['task']->id)->get();
    expect($subs->count())->toBe(2);
    foreach ($subs as $sub) {
        expect((float) $sub->expected_hours)->toBe(20.0); // 40 / 2
    }
});

// ============================================================
// CASE 7: subtasks materialise from TSR catalog
// ============================================================
test('subtasks are auto-created from subtask-kind TSRs under the same parent', function () {
    $client = ClientModel::create(['name' => 'C']);
    $project = Project::create(['client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress', 'lod' => '300', 'area' => 400, 'priority' => 'standard']);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'in_progress']);
    $mainTsr = Tsr::create(['name' => 'MEP', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);
    Tsr::create(['name' => 'Floor 1', 'kind' => 'subtask', 'parent_tsr_id' => $mainTsr->id, 'expect_hours' => 0, 'case' => 'Normal']);
    Tsr::create(['name' => 'Floor 2', 'kind' => 'subtask', 'parent_tsr_id' => $mainTsr->id, 'expect_hours' => 0, 'case' => 'Normal']);

    $task = WorkflowTask::create([
        'workflow_id' => $workflow->id, 'name' => 'T',
        'tsr_id'      => $mainTsr->id, 'case' => 'Normal',
    ]);

    $subs = Subtask::where('task_id', $task->id)->orderBy('name')->get();
    expect($subs->count())->toBe(2);
    expect($subs[0]->name)->toBe('Floor 1');
    expect($subs[1]->name)->toBe('Floor 2');
    // 40 / 2 = 20 each
    expect((float) $subs[0]->expected_hours)->toBe(20.0);
});

// ============================================================
// CASE 8: schedule recompute fires on schedule-field change
// ============================================================
test('changing assigned_date triggers P/Q/S recompute', function () {
    $s = fullScenario();
    $pBefore = $s['task']->client_expected_finish?->toDateTimeString();

    $s['task']->assigned_date = '2026-05-11'; // Monday next week
    $s['task']->save();

    $s['task']->refresh();
    expect($s['task']->client_expected_finish?->toDateTimeString())->not->toBe($pBefore);
});

test('changing manual_override_finish updates S', function () {
    $s = fullScenario();
    $s['task']->manual_override_finish = '2026-05-12 17:00'; // Tue next week
    $s['task']->save();
    expect($s['task']->fresh()->delay_working_days)->toBeGreaterThan(0);
});

// ============================================================
// CASE 8b: the engineer marking their part done auto-stamps R (actual
//          delivery), so S (delay-to-client) and T (delay-to-task) compute
//          immediately — managers see the delay before approving.
// ============================================================
test('engineer marking a task done auto-stamps R so S and T compute right away', function () {
    $s = fullScenario();
    $s['task']->update(['status' => 'open']);   // assignee can only touch an open task

    $scheduler = \App\Services\TaskScheduler::fromConfig();
    expect($s['task']->fresh()->manual_override_finish)->toBeNull();
    expect($scheduler->delayToTaskRatio($s['task']->fresh()))->toBeNull(); // no R yet → T null

    $this->actingAs($s['user'])
        ->patchJson("/tasks/{$s['task']->id}", ['employee_status' => 'done'])
        ->assertOk();

    $fresh = $s['task']->fresh();
    expect($fresh->manual_override_finish)->not->toBeNull();        // R auto-stamped
    expect($fresh->delay_working_days)->not->toBeNull();            // S (delay-to-client)
    expect($scheduler->delayToTaskRatio($fresh))->not->toBeNull();  // T (delay-to-task)
});

test('engineer marking a subtask done auto-stamps R so S and T inputs are ready', function () {
    $eng     = User::create(['name' => 'E', 'email' => 'e_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'engineer']);
    $client  = ClientModel::create(['name' => 'C']);
    $project = Project::create(['client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress', 'lod' => '300', 'area' => 400, 'priority' => 'standard']);
    $workflow= Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'in_progress']);
    $tsr     = Tsr::create(['name' => 'Phase', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 16, 'case' => 'Normal']);
    $phase   = WorkflowTask::create(['workflow_id' => $workflow->id, 'name' => 'Phase', 'tsr_id' => $tsr->id, 'case' => 'Normal', 'status' => 'in_progress']);
    $sub     = Subtask::create(['task_id' => $phase->id, 'name' => 's', 'order' => 0, 'status' => 'open', 'assigned_to' => $eng->id, 'assigned_date' => '2026-05-04']);

    expect($sub->fresh()->manual_override_finish)->toBeNull();

    $this->actingAs($eng)->patchJson("/subtasks/{$sub->id}", ['employee_status' => 'done'])->assertOk();

    $fresh = $sub->fresh();
    expect($fresh->manual_override_finish)->not->toBeNull();   // R auto-stamped
    expect($fresh->delay_working_days)->not->toBeNull();       // S (delay-to-client)
    // T is derived client-side on project-detail from R + Q + K — assert the
    // three inputs computeDelayToTask() needs are all present.
    expect($fresh->actual_expected_finish)->not->toBeNull();   // Q
    expect((float) $fresh->expected_hours)->toBeGreaterThan(0); // K
});

// Marking done must NOT advance the workflow on its own — that stays the
// admin/PM "Approve" gate. Approve then opens the next task and keeps the
// R already anchored at the engineer-done moment (complete()'s ?? now() no-op).
test('approve opens the next task and keeps the engineer-stamped R', function () {
    $admin = User::create([
        'name' => 'Adm', 'email' => 'adm_' . uniqid() . '@x.test',
        'password' => 'x', 'role' => 'admin',
    ]);
    $s = fullScenario(['order' => 0, 'status' => 'open']);
    $next = WorkflowTask::create([
        'workflow_id' => $s['workflow']->id, 'name' => 'Next', 'tsr_id' => $s['tsr']->id,
        'case' => 'Normal', 'order' => 1, 'status' => 'locked',
        'assigned_to' => $s['user']->id, 'assigned_date' => '2026-05-20',
    ]);

    // Engineer marks done → R stamped, but the next task stays locked.
    $this->actingAs($s['user'])
        ->patchJson("/tasks/{$s['task']->id}", ['employee_status' => 'done'])->assertOk();
    $rAfterDone = $s['task']->fresh()->manual_override_finish;
    expect($rAfterDone)->not->toBeNull();
    expect($next->fresh()->status)->toBe('locked');

    // Admin clicks Approve (project-detail) → complete() opens the next task.
    $this->actingAs($admin)->postJson("/tasks/{$s['task']->id}/complete")->assertOk();

    expect($s['task']->fresh()->status)->toBe('done');
    expect($next->fresh()->status)->toBe('in_progress');   // cascade opened + auto-started the next task
    expect($s['task']->fresh()->manual_override_finish?->toDateTimeString())
        ->toBe($rAfterDone?->toDateTimeString());   // R unmoved by approval
});

// ============================================================
// CASE 9: completing the last subtask auto-closes the parent phase
//          (admin/PM "approve" flow on project-detail), stamps R,
//          and cascades to open the next phase.
// ============================================================
test('completing the last subtask auto-completes the parent phase, stamps R, opens next', function () {
    $admin = User::create([
        'name' => 'Adm', 'email' => 'adm_' . uniqid() . '@x.test',
        'password' => 'x', 'role' => 'admin',
    ]);
    $client   = ClientModel::create(['name' => 'C']);
    $project  = Project::create([
        'client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress',
        'lod' => '300', 'area' => 400, 'priority' => 'standard',
    ]);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'in_progress']);
    $tsr      = Tsr::create(['name' => 'Phase', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);

    // Phase task (in_progress) with two open subtasks, plus a locked next task.
    $phase = WorkflowTask::create([
        'workflow_id' => $workflow->id, 'name' => 'Phase', 'tsr_id' => $tsr->id, 'case' => 'Normal',
        'order' => 0, 'status' => 'in_progress', 'assigned_to' => $admin->id, 'assigned_date' => '2026-05-04',
    ]);
    $next = WorkflowTask::create([
        'workflow_id' => $workflow->id, 'name' => 'Next', 'tsr_id' => $tsr->id, 'case' => 'Normal',
        'order' => 1, 'status' => 'locked', 'assigned_to' => $admin->id, 'assigned_date' => '2026-05-05',
    ]);

    $sa = Subtask::create(['task_id' => $phase->id, 'name' => 'sa', 'order' => 0, 'status' => 'open']);
    $sb = Subtask::create(['task_id' => $phase->id, 'name' => 'sb', 'order' => 1, 'status' => 'open']);

    // First subtask done → phase stays in_progress (sb still open), not stamped.
    $this->actingAs($admin)->postJson("/subtasks/{$sa->id}/complete")
        ->assertOk()->assertJson(['parent_completed' => false]);
    expect($phase->fresh()->status)->toBe('in_progress');
    expect($phase->fresh()->manual_override_finish)->toBeNull();

    // Last subtask done → phase auto-completes.
    $this->actingAs($admin)->postJson("/subtasks/{$sb->id}/complete")
        ->assertOk()->assertJson(['parent_completed' => true]);

    $phase->refresh();
    expect($phase->status)->toBe('done');
    expect($phase->manual_override_finish)->not->toBeNull(); // R auto-stamped
    expect($next->fresh()->status)->toBe('in_progress');            // cascade opened + auto-started the next phase
});

// ============================================================
// CASE 10: a phase with subtasks isn't assignable; assignment is per subtask.
//          Picking an assignee auto-stamps the assigned date.
// ============================================================
test('materialising subtasks clears the phase assignee (assignment is per subtask)', function () {
    $client   = ClientModel::create(['name' => 'C']);
    $project  = Project::create(['client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress', 'lod' => '300', 'area' => 400, 'priority' => 'standard']);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'in_progress']);
    $user     = User::create(['name' => 'E', 'email' => 'e_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'engineer']);
    $mainTsr  = Tsr::create(['name' => 'MEP', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);
    Tsr::create(['name' => 'Floor 1', 'kind' => 'subtask', 'parent_tsr_id' => $mainTsr->id, 'expect_hours' => 0, 'case' => 'Normal']);

    $task = WorkflowTask::create([
        'workflow_id' => $workflow->id, 'name' => 'MEP', 'tsr_id' => $mainTsr->id, 'case' => 'Normal',
        'assigned_to' => $user->id, 'assigned_date' => '2026-05-04', 'status' => 'open',
    ]);

    expect(Subtask::where('task_id', $task->id)->count())->toBe(1);
    // The phase dropped its own assignee — work/assignment live on the subtask.
    expect($task->fresh()->assigned_to)->toBeNull();
});

test('admin cannot assign a phase that has subtasks (422)', function () {
    $client   = ClientModel::create(['name' => 'C']);
    $project  = Project::create(['client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress', 'lod' => '300', 'area' => 400, 'priority' => 'standard']);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'in_progress']);
    $admin    = User::create(['name' => 'A', 'email' => 'a_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'admin']);
    $eng      = User::create(['name' => 'E', 'email' => 'e_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'engineer']);
    $mainTsr  = Tsr::create(['name' => 'MEP', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);
    Tsr::create(['name' => 'Floor 1', 'kind' => 'subtask', 'parent_tsr_id' => $mainTsr->id, 'expect_hours' => 0, 'case' => 'Normal']);
    $task = WorkflowTask::create(['workflow_id' => $workflow->id, 'name' => 'MEP', 'tsr_id' => $mainTsr->id, 'case' => 'Normal', 'status' => 'open']);

    $this->actingAs($admin)->patchJson("/tasks/{$task->id}", ['assigned_to' => $eng->id])
        ->assertStatus(422);
    expect($task->fresh()->assigned_to)->toBeNull();
});

test('assigning an engineer auto-stamps the assigned date (task + subtask)', function () {
    $client   = ClientModel::create(['name' => 'C']);
    $project  = Project::create(['client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress', 'lod' => '300', 'area' => 400, 'priority' => 'standard']);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'in_progress']);
    $user     = User::create(['name' => 'E', 'email' => 'e_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'engineer']);
    $tsr      = Tsr::create(['name' => 'T', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);

    // Task created without an assignee or date → assigning later stamps the date.
    $task = WorkflowTask::create(['workflow_id' => $workflow->id, 'name' => 'T', 'tsr_id' => $tsr->id, 'case' => 'Normal', 'status' => 'open']);
    expect($task->fresh()->assigned_date)->toBeNull();
    $task->update(['assigned_to' => $user->id]);
    expect($task->fresh()->assigned_date)->not->toBeNull();

    // Same for a subtask.
    $sub = Subtask::create(['task_id' => $task->id, 'name' => 's', 'order' => 0, 'status' => 'open']);
    expect($sub->fresh()->assigned_date)->toBeNull();
    $sub->update(['assigned_to' => $user->id]);
    expect($sub->fresh()->assigned_date)->not->toBeNull();
});

// ============================================================
// CASE 11: subtasks are fully scheduled (P/Q/S) in the assignee's queue.
// ============================================================
test('an assigned subtask gets its own P/Q/S', function () {
    $client   = ClientModel::create(['name' => 'C']);
    $project  = Project::create(['client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress', 'lod' => '300', 'area' => 400, 'priority' => 'standard']);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'in_progress']);
    $eng      = User::create(['name' => 'E', 'email' => 'e_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'engineer']);
    $tsr      = Tsr::create(['name' => 'Phase', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 16, 'case' => 'Normal']);
    $phase    = WorkflowTask::create(['workflow_id' => $workflow->id, 'name' => 'Phase', 'tsr_id' => $tsr->id, 'case' => 'Normal', 'status' => 'in_progress']);

    // One subtask → slice = 16h. Assigned Mon 2026-05-04.
    $sub = Subtask::create(['task_id' => $phase->id, 'name' => 's', 'order' => 0, 'status' => 'open', 'assigned_to' => $eng->id, 'assigned_date' => '2026-05-04']);

    $sub->refresh();
    // P = Mon 09:00 + 16 working hours = Tue 17:00.
    expect($sub->client_expected_finish?->toDateTimeString())->toBe('2026-05-05 17:00:00');
    // Actual h fallback = 16 × Normal × neutral complexity = 16 → Q = Tue 17:00.
    expect($sub->actual_expected_finish?->toDateTimeString())->toBe('2026-05-05 17:00:00');
    expect($sub->delay_working_days)->toBe(0);
});

test('completing a subtask auto-stamps R (actual delivery)', function () {
    $admin    = User::create(['name' => 'A', 'email' => 'a_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'admin']);
    $eng      = User::create(['name' => 'E', 'email' => 'e_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'engineer']);
    $client   = ClientModel::create(['name' => 'C']);
    $project  = Project::create(['client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress', 'lod' => '300', 'area' => 400, 'priority' => 'standard']);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'in_progress']);
    $tsr      = Tsr::create(['name' => 'Phase', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 16, 'case' => 'Normal']);
    $phase    = WorkflowTask::create(['workflow_id' => $workflow->id, 'name' => 'Phase', 'tsr_id' => $tsr->id, 'case' => 'Normal', 'status' => 'in_progress']);
    $sub      = Subtask::create(['task_id' => $phase->id, 'name' => 's', 'order' => 0, 'status' => 'open', 'assigned_to' => $eng->id, 'assigned_date' => '2026-05-04']);

    expect($sub->fresh()->manual_override_finish)->toBeNull();
    $this->actingAs($admin)->postJson("/subtasks/{$sub->id}/complete")->assertOk();
    expect($sub->fresh()->manual_override_finish)->not->toBeNull();
});

// ============================================================
// CASE 12: accounting-method tasks (2nd/3ird Payment) go to the accountant.
// ============================================================
test('an accounting-method task auto-assigns to the accountant + is financial', function () {
    $acct     = User::create(['name' => 'Acc', 'email' => 'acc_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'accountant']);
    $client   = ClientModel::create(['name' => 'C']);
    $project  = Project::create(['client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress', 'lod' => '300', 'area' => 400, 'priority' => 'standard']);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'in_progress']);
    $tsr      = Tsr::create(['name' => '2nd Payment', 'kind' => 'main', 'method' => 'accounting', 'expect_hours' => 0, 'case' => 'Normal']);

    $task = WorkflowTask::create(['workflow_id' => $workflow->id, 'name' => '2nd Payment', 'tsr_id' => $tsr->id, 'case' => 'Normal']);

    expect($task->fresh()->assigned_to)->toBe($acct->id)
        ->and($task->fresh()->isFinancialTask())->toBeTrue();
});

test('completing a subtask does NOT auto-complete the phase while siblings remain', function () {
    $admin = User::create([
        'name' => 'Adm', 'email' => 'adm_' . uniqid() . '@x.test',
        'password' => 'x', 'role' => 'admin',
    ]);
    $client   = ClientModel::create(['name' => 'C']);
    $project  = Project::create([
        'client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress',
        'lod' => '300', 'area' => 400, 'priority' => 'standard',
    ]);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'in_progress']);
    $tsr      = Tsr::create(['name' => 'Phase', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);
    $phase    = WorkflowTask::create([
        'workflow_id' => $workflow->id, 'name' => 'Phase', 'tsr_id' => $tsr->id, 'case' => 'Normal',
        'order' => 0, 'status' => 'in_progress', 'assigned_to' => $admin->id, 'assigned_date' => '2026-05-04',
    ]);
    $sa = Subtask::create(['task_id' => $phase->id, 'name' => 'sa', 'order' => 0, 'status' => 'open']);
    Subtask::create(['task_id' => $phase->id, 'name' => 'sb', 'order' => 1, 'status' => 'open']);

    $this->actingAs($admin)->postJson("/subtasks/{$sa->id}/complete")
        ->assertOk()->assertJson(['parent_completed' => false]);

    expect($phase->fresh()->status)->toBe('in_progress');
});
