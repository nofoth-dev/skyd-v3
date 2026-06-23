<?php

use App\Models\AdHocTask;
use App\Models\Project;
use App\Models\Tsr;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Models\client as ClientModel;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function adminUser(): User
{
    return User::create([
        'name' => 'Admin', 'email' => 'admin_' . uniqid() . '@x.test',
        'password' => 'x', 'role' => 'admin',
    ]);
}

function engineerUser(): User
{
    return User::create([
        'name' => 'Eng', 'email' => 'eng_' . uniqid() . '@x.test',
        'password' => 'x', 'role' => 'engineer',
    ]);
}

// ============================================================
// Model basics — ad-hoc tasks live outside workflows
// ============================================================
test('AdHocTask persists with raw hours + KPI, no factor math applied', function () {
    $user = engineerUser();
    $task = AdHocTask::create([
        'assigned_to'   => $user->id,
        'name'          => 'Re-org archive',
        'client_hours'         => 4.5,
        'kpi_point'     => 18,
        'assigned_date' => '2026-05-15',
    ]);
    expect((float) $task->client_hours)->toBe(4.5);
    expect((float) $task->kpi_point)->toBe(18.0);
    expect($task->status)->toBe('open');           // default
    expect($task->employee_status)->toBe('to_do'); // default
});

test('AdHocTask has no project/workflow, but may optionally link a single TSR', function () {
    $task = AdHocTask::create(['name' => 'X', 'client_hours' => 1]);
    expect(method_exists($task, 'workflow'))->toBeFalse();
    expect(method_exists($task, 'project'))->toBeFalse();
    expect(method_exists($task, 'assignee'))->toBeTrue();
    // An extra can be spun off a single catalog TSR — but it never joins a
    // workflow, and it's free-form (tsr_id null) by default.
    expect(method_exists($task, 'tsr'))->toBeTrue();
    expect($task->tsr_id)->toBeNull();
});

test('admin can create an extra from a TSR with separate Client h / Actual h', function () {
    $admin = adminUser();
    $tsr   = Tsr::create(['name' => 'Phase', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'actual_hours' => 3, 'case' => 'Normal']);

    $this->actingAs($admin)
        ->postJson('/ad-hoc-tasks', [
            'name'         => 'One-off phase',
            'tsr_id'       => $tsr->id,
            'client_hours' => 8,
            'actual_hours' => 3,
        ])
        ->assertCreated()
        ->assertJsonPath('tsr_id', $tsr->id)
        ->assertJsonPath('tsr.name', 'Phase')
        ->assertJsonPath('client_hours', '8.00')
        ->assertJsonPath('actual_hours', '3.00');
});

// ============================================================
// Controller permissions
// ============================================================
test('admin can create + assign an ad-hoc task', function () {
    $admin    = adminUser();
    $engineer = engineerUser();

    $this->actingAs($admin)
        ->postJson('/ad-hoc-tasks', [
            'name'          => 'Tidy server room',
            'client_hours'         => 2,
            'kpi_point'     => 8,
            'assigned_to'   => $engineer->id,
            'assigned_date' => '2026-05-15',
        ])
        ->assertCreated()
        ->assertJsonPath('name', 'Tidy server room')
        ->assertJsonPath('assignee.id', $engineer->id);
});

test('engineer cannot create ad-hoc tasks (admin/pm only)', function () {
    $engineer = engineerUser();
    $this->actingAs($engineer)
        ->postJson('/ad-hoc-tasks', ['name' => 'try', 'client_hours' => 1])
        ->assertForbidden();
});

test('engineer can flip their own employee_status on an ad-hoc task', function () {
    $admin    = adminUser();
    $engineer = engineerUser();
    $task     = AdHocTask::create([
        'name' => 'Errand', 'client_hours' => 1, 'assigned_to' => $engineer->id,
    ]);

    $this->actingAs($engineer)
        ->patchJson("/ad-hoc-tasks/{$task->id}", ['employee_status' => 'in_progress'])
        ->assertOk()
        ->assertJsonPath('employee_status', 'in_progress');
});

test('engineer cannot flip employee_status on someone else\'s ad-hoc task', function () {
    $engineer = engineerUser();
    $other    = engineerUser();
    $task     = AdHocTask::create([
        'name' => 'Other errand', 'client_hours' => 1, 'assigned_to' => $other->id,
    ]);

    $this->actingAs($engineer)
        ->patchJson("/ad-hoc-tasks/{$task->id}", ['employee_status' => 'done'])
        ->assertForbidden();
});

test('engineer cannot change hours / kpi / assigned_to even on their own row', function () {
    $engineer = engineerUser();
    $task     = AdHocTask::create([
        'name' => 'mine', 'client_hours' => 2, 'kpi_point' => 5, 'assigned_to' => $engineer->id,
    ]);

    $res = $this->actingAs($engineer)
        ->patchJson("/ad-hoc-tasks/{$task->id}", ['client_hours' => 999, 'kpi_point' => 999]);

    // Validation rejects fields outside the assignee-allowed shape.
    $res->assertStatus(422);
    expect((float) $task->fresh()->client_hours)->toBe(2.0);
    expect((float) $task->fresh()->kpi_point)->toBe(5.0);
});

test('engineer can only list their own ad-hoc tasks; admin sees everyone', function () {
    $admin = adminUser();
    $a     = engineerUser();
    $b     = engineerUser();
    AdHocTask::create(['name' => 'A', 'client_hours' => 1, 'assigned_to' => $a->id]);
    AdHocTask::create(['name' => 'B', 'client_hours' => 1, 'assigned_to' => $b->id]);

    $aRes = $this->actingAs($a)->getJson('/ad-hoc-tasks')->assertOk()->json();
    expect(count($aRes))->toBe(1);
    expect($aRes[0]['name'])->toBe('A');

    $admRes = $this->actingAs($admin)->getJson('/ad-hoc-tasks')->assertOk()->json();
    expect(count($admRes))->toBe(2);
});

test('admin can delete an ad-hoc task; engineer cannot', function () {
    $admin    = adminUser();
    $engineer = engineerUser();
    $task     = AdHocTask::create(['name' => 'temp', 'client_hours' => 1, 'assigned_to' => $engineer->id]);

    $this->actingAs($engineer)->deleteJson("/ad-hoc-tasks/{$task->id}")->assertForbidden();
    expect(AdHocTask::find($task->id))->not->toBeNull();

    $this->actingAs($admin)->deleteJson("/ad-hoc-tasks/{$task->id}")->assertNoContent();
    expect(AdHocTask::find($task->id))->toBeNull();
});

// ============================================================
// Reports integration — ad-hoc KPI rolls into employee total
// ============================================================
test('AdHocTask KPI feeds employee performance total alongside workflow KPI', function () {
    $admin    = adminUser();
    $engineer = engineerUser();

    // Workflow KPI side: one real task worth a computed KPI.
    $client   = ClientModel::create(['name' => 'C']);
    $project  = Project::create([
        'client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress',
        'lod' => '300', 'area' => 400, 'priority' => 'standard',
    ]);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'in_progress']);
    $tsr      = Tsr::create(['name' => 'X', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'case' => 'Normal']);
    WorkflowTask::create([
        'workflow_id' => $workflow->id, 'name' => 'T', 'tsr_id' => $tsr->id, 'case' => 'Normal',
        'assigned_to' => $engineer->id, 'assigned_date' => '2026-05-04',
    ]);

    // Ad-hoc side: two extras with manual KPI values that should sum into
    // the employee row's kpi_total.
    AdHocTask::create(['name' => 'a', 'client_hours' => 2, 'kpi_point' => 10, 'assigned_to' => $engineer->id]);
    AdHocTask::create(['name' => 'b', 'client_hours' => 1, 'kpi_point' => 5,  'assigned_to' => $engineer->id]);

    $res = $this->actingAs($admin)
        ->get('/reports')
        ->assertOk();

    $row = collect($res->viewData('employees'))->firstWhere('id', $engineer->id);
    expect($row)->not->toBeNull();
    // Workflow KPI for 8h × 4 × 1.0 = 32 (Normal case, area=400 baseline).
    // Plus extras 10 + 5 = 15. Total = 47.
    expect($row['extras_kpi'])->toBe(15.0);
    expect($row['kpi_total'])->toBe(47.0);
    // Total counts: 1 workflow task + 2 extras = 3.
    expect($row['total'])->toBe(3);
});

test('employee with only ad-hoc tasks still appears in the reports table', function () {
    $admin    = adminUser();
    $loner    = engineerUser();

    // No workflow tasks at all — only an extra. Used to be filtered out
    // because the report grouped on workflow_tasks.assigned_to first.
    AdHocTask::create(['name' => 'solo', 'client_hours' => 3, 'kpi_point' => 12, 'assigned_to' => $loner->id]);

    $res  = $this->actingAs($admin)->get('/reports')->assertOk();
    $row  = collect($res->viewData('employees'))->firstWhere('id', $loner->id);
    expect($row)->not->toBeNull();
    expect($row['kpi_total'])->toBe(12.0);
    expect($row['total'])->toBe(1);
});

// ============================================================
// Lifecycle auto-timestamping
// ============================================================
test('marking employee_status done auto-stamps completed_at + lifecycle status', function () {
    $eng  = engineerUser();
    $task = AdHocTask::create([
        'name' => 'Errand', 'client_hours' => 2, 'assigned_to' => $eng->id,
    ]);
    expect($task->completed_at)->toBeNull();
    expect($task->status)->toBe('open');

    $this->actingAs($eng)
        ->patchJson("/ad-hoc-tasks/{$task->id}", ['employee_status' => 'done'])
        ->assertOk();

    $task->refresh();
    // The auto-stamp is the "R" equivalent for ad-hoc tasks — without it,
    // an assignee marking themselves done left the row's finish date
    // blank in /sheet's R column.
    expect($task->completed_at)->not->toBeNull();
    expect($task->started_at)->not->toBeNull();   // back-filled by the same hook
    expect($task->status)->toBe('done');          // lifecycle follows along
});

test('first flip to employee_status=in_progress auto-stamps started_at', function () {
    $eng  = engineerUser();
    $task = AdHocTask::create([
        'name' => 'WIP', 'client_hours' => 2, 'assigned_to' => $eng->id,
    ]);
    expect($task->started_at)->toBeNull();

    $this->actingAs($eng)
        ->patchJson("/ad-hoc-tasks/{$task->id}", ['employee_status' => 'in_progress'])
        ->assertOk();

    expect($task->fresh()->started_at)->not->toBeNull();
});

test('admin un-completing a row clears completed_at', function () {
    $admin = adminUser();
    $eng   = engineerUser();
    $task  = AdHocTask::create([
        'name' => 'Reopen me', 'client_hours' => 1, 'assigned_to' => $eng->id,
        'status' => 'done', 'employee_status' => 'done',
        'started_at' => now()->subHour(), 'completed_at' => now()->subMinutes(10),
    ]);
    expect($task->completed_at)->not->toBeNull();

    $this->actingAs($admin)
        ->patchJson("/ad-hoc-tasks/{$task->id}", ['status' => 'in_progress'])
        ->assertOk();

    expect($task->fresh()->completed_at)->toBeNull();
});

test('admin directly setting status=done also stamps completed_at', function () {
    $admin = adminUser();
    $eng   = engineerUser();
    $task  = AdHocTask::create([
        'name' => 'Marked done by admin', 'client_hours' => 1, 'assigned_to' => $eng->id,
    ]);

    $this->actingAs($admin)
        ->patchJson("/ad-hoc-tasks/{$task->id}", ['status' => 'done'])
        ->assertOk();

    expect($task->fresh()->completed_at)->not->toBeNull();
});

// ============================================================
// Routes wired
// ============================================================
test('GET /extras renders the page for an authenticated user', function () {
    $this->actingAs(engineerUser())
        ->get('/extras')
        ->assertOk()
        ->assertSee('Extras');
});

// ============================================================
// Audit fixes
// ============================================================
test('an engineer cannot read someone else\'s extra task via show', function () {
    $mine   = engineerUser();
    $theirs = engineerUser();
    $task   = AdHocTask::create(['name' => 'private', 'client_hours' => 1, 'assigned_to' => $theirs->id]);

    $this->actingAs($mine)->getJson("/ad-hoc-tasks/{$task->id}")->assertForbidden();
    $this->actingAs($theirs)->getJson("/ad-hoc-tasks/{$task->id}")->assertOk(); // own row is fine
    $this->actingAs(adminUser())->getJson("/ad-hoc-tasks/{$task->id}")->assertOk(); // manager sees all
});

test('admin setting status=done syncs employee_status=done (no misclassification)', function () {
    $eng  = engineerUser();
    $task = AdHocTask::create(['name' => 'x', 'client_hours' => 1, 'assigned_to' => $eng->id]);

    $this->actingAs(adminUser())->patchJson("/ad-hoc-tasks/{$task->id}", ['status' => 'done'])->assertOk();

    expect($task->fresh()->employee_status)->toBe('done');
});

test('a blocked user is logged out on the next authenticated request', function () {
    $u = engineerUser();
    $u->forceFill(['is_blocked' => true])->save();

    $this->actingAs($u)->get('/sheet')->assertRedirect('/login');
    $this->actingAs($u)->getJson('/ad-hoc-tasks')->assertForbidden();
});

// ============================================================
// Assignee role-fit — mirror WorkflowTaskController so a BD (or any
// non-working role) can't be put on an extra and silently collect KPI.
// ============================================================
test('assigning an extra to a business developer is rejected (422)', function () {
    $bd = User::create([
        'name' => 'Biz Dev', 'email' => 'bd_' . uniqid() . '@x.test',
        'password' => 'x', 'role' => 'business developer',
    ]);

    $this->actingAs(adminUser())
        ->postJson('/ad-hoc-tasks', ['name' => 'Pitch', 'client_hours' => 1, 'assigned_to' => $bd->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['assigned_to']);
});

test('re-assigning an existing extra onto a BD is rejected (422)', function () {
    $eng  = engineerUser();
    $bd   = User::create([
        'name' => 'Biz Dev', 'email' => 'bd_' . uniqid() . '@x.test',
        'password' => 'x', 'role' => 'business developer',
    ]);
    $task = AdHocTask::create(['name' => 'x', 'client_hours' => 1, 'assigned_to' => $eng->id]);

    $this->actingAs(adminUser())
        ->patchJson("/ad-hoc-tasks/{$task->id}", ['assigned_to' => $bd->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['assigned_to']);

    expect($task->fresh()->assigned_to)->toBe($eng->id); // unchanged
});

test('an engineer is a valid extra assignee', function () {
    $eng = engineerUser();

    $this->actingAs(adminUser())
        ->postJson('/ad-hoc-tasks', ['name' => 'Site visit', 'client_hours' => 1, 'assigned_to' => $eng->id])
        ->assertCreated()
        ->assertJsonPath('assigned_to', $eng->id);
});

// ============================================================
// Auto-scored KPI — from the TSR formula, else Client h × scale.
// ============================================================
test('creating from a TSR auto-scores KPI = baseline × 4 × factor', function () {
    $tsr = Tsr::create([
        'name' => 'Phase', 'kind' => 'main', 'method' => 'waterfall',
        'expect_hours' => 8, 'factor' => 1.5, 'case' => 'Normal',
    ]);

    $this->actingAs(adminUser())
        ->postJson('/ad-hoc-tasks', ['name' => 'One-off', 'tsr_id' => $tsr->id, 'client_hours' => 8])
        ->assertCreated()
        ->assertJsonPath('kpi_point', '48.00'); // 8 × 4 × 1.5
});

test('creating a free-form extra auto-scores KPI = Client h × 4', function () {
    $this->actingAs(adminUser())
        ->postJson('/ad-hoc-tasks', ['name' => 'Tidy archive', 'client_hours' => 5])
        ->assertCreated()
        ->assertJsonPath('kpi_point', '20.00'); // 5 × 4
});

test('an explicit kpi_point overrides the auto score', function () {
    $tsr = Tsr::create(['name' => 'P', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'case' => 'Normal']);

    $this->actingAs(adminUser())
        ->postJson('/ad-hoc-tasks', ['name' => 'x', 'tsr_id' => $tsr->id, 'client_hours' => 8, 'kpi_point' => 99])
        ->assertCreated()
        ->assertJsonPath('kpi_point', '99.00');
});

test('a leave-method TSR scores no KPI', function () {
    $tsr = Tsr::create(['name' => 'Day off', 'kind' => 'main', 'method' => 'leave', 'expect_hours' => 8, 'case' => 'Normal']);

    $this->actingAs(adminUser())
        ->postJson('/ad-hoc-tasks', ['name' => 'Leave', 'tsr_id' => $tsr->id, 'client_hours' => 8])
        ->assertCreated()
        ->assertJsonPath('kpi_point', null);
});

test('updating Client h on a free-form extra re-scores KPI', function () {
    $task = AdHocTask::create(['name' => 'x', 'client_hours' => 2, 'kpi_point' => 8]);

    $this->actingAs(adminUser())
        ->patchJson("/ad-hoc-tasks/{$task->id}", ['client_hours' => 10])
        ->assertOk()
        ->assertJsonPath('kpi_point', '40.00'); // 10 × 4 (kpi_point not resent → recomputed)
});

test('a name-only update leaves the stored KPI untouched', function () {
    $task = AdHocTask::create(['name' => 'x', 'client_hours' => 2, 'kpi_point' => 99]);

    $this->actingAs(adminUser())
        ->patchJson("/ad-hoc-tasks/{$task->id}", ['name' => 'renamed'])
        ->assertOk()
        ->assertJsonPath('kpi_point', '99.00');
});
