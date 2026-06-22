<?php

use App\Models\Project;
use App\Models\Tsr;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Models\WorkflowTemplate;
use App\Models\WorkflowTemplateTask;
use App\Models\client as ClientModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function holdAdmin(): User
{
    return User::create([
        'name' => 'Admin', 'email' => 'admin_' . uniqid() . '@x.test',
        'password' => 'x', 'role' => 'admin',
    ]);
}

function holdPm(): User
{
    return User::create([
        'name' => 'PM', 'email' => 'pm_' . uniqid() . '@x.test',
        'password' => 'x', 'role' => 'pm',
    ]);
}

/**
 * Project with a *started* workflow: task A open, task B locked behind it.
 * That's the realistic state a hold freezes.
 */
function holdFixture(): array
{
    $client  = ClientModel::create(['name' => 'Acme']);
    $project = Project::create([
        'client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress',
        'lod' => '300', 'area' => 400, 'priority' => 'standard',
    ]);

    $tsr = Tsr::create(['name' => 'STRC. Design', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);

    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'pending']);
    $a = WorkflowTask::create(['workflow_id' => $workflow->id, 'name' => 'A', 'tsr_id' => $tsr->id, 'order' => 0, 'case' => 'Normal']);
    $b = WorkflowTask::create(['workflow_id' => $workflow->id, 'name' => 'B', 'tsr_id' => $tsr->id, 'order' => 1, 'case' => 'Normal']);

    $workflow->refresh()->start();

    return compact('client', 'project', 'workflow', 'a', 'b');
}

// ============================================================
// Status enum
// ============================================================

test('project can be moved to waiting', function () {
    $f = holdFixture();

    $this->actingAs(holdAdmin())
        ->patchJson("/projects/{$f['project']->id}", ['status' => 'waiting'])
        ->assertOk();

    expect($f['project']->fresh()->status)->toBe('waiting');
});

test('legacy issues status is rejected', function () {
    $f = holdFixture();

    $this->actingAs(holdAdmin())
        ->patchJson("/projects/{$f['project']->id}", ['status' => 'issues'])
        ->assertStatus(422);
});

// ============================================================
// Hold requires reason + deadline
// ============================================================

test('holding without reason or deadline is rejected', function () {
    $f = holdFixture();

    $this->actingAs(holdAdmin())
        ->patchJson("/projects/{$f['project']->id}", ['status' => 'hold'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['hold_reason', 'hold_until']);
});

test('hold_until must be a future date', function () {
    $f = holdFixture();

    $this->actingAs(holdAdmin())
        ->patchJson("/projects/{$f['project']->id}", [
            'status' => 'hold',
            'hold_reason' => 'Awaiting municipality',
            'hold_until' => Carbon::yesterday()->toDateString(),
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['hold_until']);
});

// ============================================================
// Hold locks active tasks (state preserved) and resume restores them
// ============================================================

test('holding locks active tasks and snapshots their prior status', function () {
    $f = holdFixture();

    // Sanity: A auto-started, B is locked after start().
    expect($f['a']->fresh()->status)->toBe('in_progress');
    expect($f['b']->fresh()->status)->toBe('locked');

    $this->actingAs(holdAdmin())
        ->patchJson("/projects/{$f['project']->id}", [
            'status' => 'hold',
            'hold_reason' => 'Awaiting municipality response',
            'hold_until' => Carbon::now()->addDays(7)->toDateString(),
        ])
        ->assertOk();

    $project = $f['project']->fresh();
    expect($project->status)->toBe('hold');
    expect($project->hold_reason)->toBe('Awaiting municipality response');
    expect($project->hold_until)->not->toBeNull();

    // The open task is locked, its prior status stashed; the already-locked
    // task is left untouched (no snapshot).
    expect($f['a']->fresh()->status)->toBe('locked');
    expect($f['a']->fresh()->status_before_hold)->toBe('in_progress');
    expect($f['b']->fresh()->status)->toBe('locked');
    expect($f['b']->fresh()->status_before_hold)->toBeNull();
});

test('resuming a held project restores tasks and clears hold metadata', function () {
    $f = holdFixture();
    $admin = holdAdmin();

    $this->actingAs($admin)->patchJson("/projects/{$f['project']->id}", [
        'status' => 'hold',
        'hold_reason' => 'Awaiting municipality',
        'hold_until' => Carbon::now()->addDays(7)->toDateString(),
    ])->assertOk();

    expect($f['a']->fresh()->status)->toBe('locked');

    // Resume.
    $this->actingAs($admin)->patchJson("/projects/{$f['project']->id}", [
        'status' => 'in_progress',
    ])->assertOk();

    $project = $f['project']->fresh();
    expect($project->status)->toBe('in_progress');
    expect($project->hold_reason)->toBeNull();
    expect($project->hold_until)->toBeNull();
    expect($project->hold_notified_at)->toBeNull();

    // Task A back to exactly where it was; snapshot cleared.
    expect($f['a']->fresh()->status)->toBe('in_progress');
    expect($f['a']->fresh()->status_before_hold)->toBeNull();
});

// ============================================================
// Expired-hold notification command
// ============================================================

test('holds:notify-expired pings admin + pm once and stamps the flag', function () {
    $f = holdFixture();
    $admin = holdAdmin();
    $pm    = holdPm();

    // Put the project on hold with a deadline already in the past. Use a
    // fresh instance (like route-model binding gives the controller) so the
    // status change is seen as dirty — the in-memory fixture model still
    // carries the creation-time guard's transient 'hold' value.
    $f['project']->fresh()->update([
        'status' => 'hold',
        'hold_reason' => 'Awaiting municipality',
        'hold_until' => Carbon::now()->subDay(),
        'hold_notified_at' => null,
    ]);

    expect($f['project']->fresh()->holdExpired())->toBeTrue();

    $this->artisan('holds:notify-expired')->assertExitCode(0);

    expect($admin->fresh()->notifications()->count())->toBe(1);
    expect($pm->fresh()->notifications()->count())->toBe(1);
    expect($f['project']->fresh()->hold_notified_at)->not->toBeNull();

    // Second run must not re-notify (flag is set).
    $this->artisan('holds:notify-expired')->assertExitCode(0);
    expect($admin->fresh()->notifications()->count())->toBe(1);
});

test('a future hold deadline is not flagged as expired', function () {
    $f = holdFixture();
    $f['project']->update([
        'status' => 'hold',
        'hold_reason' => 'Awaiting municipality',
        'hold_until' => Carbon::now()->addDays(3),
    ]);

    expect($f['project']->fresh()->holdExpired())->toBeFalse();

    $this->artisan('holds:notify-expired')->assertExitCode(0);
    expect($f['project']->fresh()->hold_notified_at)->toBeNull();
});

// ============================================================
// Regression: review findings
// ============================================================

test('a project cannot be created directly as hold', function () {
    $client = ClientModel::create(['name' => 'Acme']);
    $tsr = Tsr::create(['name' => 'T', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'case' => 'Normal']);
    $template = WorkflowTemplate::create(['name' => 'Diamond', 'is_active' => true]);
    WorkflowTemplateTask::create(['template_id' => $template->id, 'tsr_id' => $tsr->id, 'name' => 'T', 'order' => 0]);

    $this->actingAs(holdAdmin())
        ->postJson('/projects', [
            'client_id' => $client->id, 'name' => 'P', 'template_id' => $template->id,
            'status' => 'hold', 'hold_reason' => 'x', 'hold_until' => Carbon::now()->addDays(5)->toDateString(),
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['status']);
});

test('editing an unrelated field on a held project does not re-trigger the expiry alert', function () {
    $f = holdFixture();
    $admin = holdAdmin();
    holdPm();

    $f['project']->fresh()->update([
        'status' => 'hold',
        'hold_reason' => 'Awaiting municipality',
        'hold_until' => Carbon::now()->subDay(),
        'hold_notified_at' => null,
    ]);

    $this->artisan('holds:notify-expired')->assertExitCode(0);
    expect($f['project']->fresh()->hold_notified_at)->not->toBeNull();
    $notifiedCount = $admin->fresh()->notifications()->count();
    expect($notifiedCount)->toBe(1);

    // Edit an unrelated field — must NOT clear hold_notified_at.
    $this->actingAs($admin)
        ->patchJson("/projects/{$f['project']->id}", ['name' => 'Renamed'])
        ->assertOk();
    expect($f['project']->fresh()->hold_notified_at)->not->toBeNull();

    // Daily run again → no new notification.
    $this->artisan('holds:notify-expired')->assertExitCode(0);
    expect($admin->fresh()->notifications()->count())->toBe(1);
});

test('completing a task on a held project is blocked', function () {
    $f = holdFixture();
    $admin = holdAdmin();

    $this->actingAs($admin)->patchJson("/projects/{$f['project']->id}", [
        'status' => 'hold',
        'hold_reason' => 'Awaiting municipality',
        'hold_until' => Carbon::now()->addDays(7)->toDateString(),
    ])->assertOk();

    // Task A is locked (frozen) — completing it must be rejected, not let
    // the cascade advance and orphan the hold.
    $this->actingAs($admin)
        ->postJson("/tasks/{$f['a']->id}/complete")
        ->assertStatus(422);

    expect($f['a']->fresh()->status)->toBe('locked');
    expect($f['a']->fresh()->status_before_hold)->toBe('in_progress');
});

test('a task appended while a project is held stays locked (no auto-open)', function () {
    $f = holdFixture();

    $f['project']->fresh()->update([
        'status' => 'hold',
        'hold_reason' => 'Awaiting municipality',
        'hold_until' => Carbon::now()->addDays(7),
    ]);

    // Creating a task fires the `created` hook's openIfReady(); on a held
    // project it must stay locked rather than going live.
    $tsr = Tsr::create(['name' => 'New', 'kind' => 'main', 'method' => 'Resp', 'expect_hours' => 4, 'case' => 'Normal']);
    $new = WorkflowTask::create([
        'workflow_id' => $f['workflow']->id, 'name' => 'C', 'tsr_id' => $tsr->id, 'order' => 5, 'case' => 'Normal',
    ]);

    expect($new->fresh()->status)->toBe('locked');
});

test('resume does not resurrect a task that settled during the hold', function () {
    $f = holdFixture();
    $admin = holdAdmin();

    $this->actingAs($admin)->patchJson("/projects/{$f['project']->id}", [
        'status' => 'hold',
        'hold_reason' => 'Awaiting municipality',
        'hold_until' => Carbon::now()->addDays(7)->toDateString(),
    ])->assertOk();

    // Simulate the task being settled to `done` mid-hold by some other path
    // (bypassing the complete() guard via a quiet write).
    $a = $f['a']->fresh();
    $a->status = 'done';
    $a->saveQuietly();

    // Resume — restoreTasks must NOT rewind 'done' back to the snapshot.
    $this->actingAs($admin)->patchJson("/projects/{$f['project']->id}", [
        'status' => 'in_progress',
    ])->assertOk();

    expect($f['a']->fresh()->status)->toBe('done');
    expect($f['a']->fresh()->status_before_hold)->toBeNull();
});

// ============================================================
// Picking a start_date while held must NOT lift the hold
// ============================================================

/**
 * Project created with a template but NO start_date: the workflow
 * materialises `pending` with every task locked, and the create flow un-snaps
 * the project from the no-workflow hold back to in_progress.
 */
function pendingWorkflowProject(): array
{
    $client  = ClientModel::create(['name' => 'Pend']);
    $project = Project::create([
        'client_id' => $client->id, 'name' => 'PW', 'status' => 'in_progress',
        'lod' => '300', 'area' => 400, 'priority' => 'standard',
        // deliberately NO start_date
    ]);
    $tsr = Tsr::create(['name' => 'Solo', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'case' => 'Normal']);
    $tpl = WorkflowTemplate::create(['name' => 'Bronze', 'is_active' => true]);
    WorkflowTemplateTask::create(['template_id' => $tpl->id, 'tsr_id' => $tsr->id, 'name' => 'Solo', 'order' => 0]);
    $workflow = $tpl->applyToProject($project);
    // Mirror the controllers' un-snap from the workflow-less hold.
    $project->refresh();
    if ($project->status === 'hold') {
        $project->update(['status' => 'in_progress']);
    }

    return compact('project', 'workflow');
}

test('setting a start_date on a GENUINELY held project does not lift the hold or auto-start tasks', function () {
    $admin = holdAdmin();
    $f = pendingWorkflowProject();

    // Genuinely hold the project (reason + deadline).
    $this->actingAs($admin)->patchJson("/projects/{$f['project']->id}", [
        'status' => 'hold',
        'hold_reason' => 'Client paused the engagement',
        'hold_until' => Carbon::now()->addDays(10)->toDateString(),
    ])->assertOk();

    // Pick a start_date WHILE the project is held — must be a no-op on lifecycle.
    $this->actingAs($admin)->patchJson("/projects/{$f['project']->id}", [
        'start_date' => '2026-07-01',
    ])->assertOk();

    $project = $f['project']->fresh();
    expect($project->status)->toBe('hold');                       // hold intact
    expect($project->hold_reason)->toBe('Client paused the engagement');
    expect($f['workflow']->fresh()->status)->toBe('pending');     // workflow frozen
    expect($f['workflow']->tasks()->first()->fresh()->status)->toBe('locked');
});

test('resuming a held project that picked a start_date mid-hold starts the workflow', function () {
    $admin = holdAdmin();
    $f = pendingWorkflowProject();

    $this->actingAs($admin)->patchJson("/projects/{$f['project']->id}", [
        'status' => 'hold',
        'hold_reason' => 'Client paused the engagement',
        'hold_until' => Carbon::now()->addDays(10)->toDateString(),
    ])->assertOk();

    $this->actingAs($admin)->patchJson("/projects/{$f['project']->id}", [
        'start_date' => '2026-07-01',
    ])->assertOk();

    // Resume — the still-pending workflow with a start_date must now start, so
    // the project doesn't sit forever with locked tasks and a dead workflow.
    $this->actingAs($admin)->patchJson("/projects/{$f['project']->id}", [
        'status' => 'in_progress',
    ])->assertOk();

    expect($f['workflow']->fresh()->status)->toBe('in_progress');
    expect($f['workflow']->tasks()->first()->fresh()->status)->toBe('in_progress');
});
