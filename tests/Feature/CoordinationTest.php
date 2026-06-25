<?php

use App\Models\Project;
use App\Models\Subtask;
use App\Models\Tsr;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Models\client as ClientModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function coordAdmin(): User
{
    return User::create(['name' => 'Admin', 'email' => 'admin_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'admin']);
}

function coordPm(): User
{
    return User::create(['name' => 'PM', 'email' => 'pm_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'pm']);
}

function coordEngineer(): User
{
    return User::create(['name' => 'Eng', 'email' => 'eng_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'engineer']);
}

/**
 * Started workflow: task A open (its TSR carries a 2-day cycle), task B locked
 * behind it. The exact shape the Coordination board surfaces — open + next.
 */
function coordFixture(int $cycle = 2): array
{
    $client  = ClientModel::create(['name' => 'Acme']);
    $project = Project::create([
        'client_id' => $client->id, 'name' => 'Tower P', 'status' => 'in_progress',
        'lod' => '300', 'area' => 400, 'priority' => 'standard',
    ]);

    $openTsr = Tsr::create(['name' => 'Sales Meeting', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'case' => 'Normal', 'notification_cycle' => $cycle]);
    $nextTsr = Tsr::create(['name' => 'STRC. Design', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 40, 'case' => 'Normal']);

    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'pending']);
    $a = WorkflowTask::create(['workflow_id' => $workflow->id, 'name' => 'A', 'tsr_id' => $openTsr->id, 'order' => 0, 'case' => 'Normal']);
    $b = WorkflowTask::create(['workflow_id' => $workflow->id, 'name' => 'B', 'tsr_id' => $nextTsr->id, 'order' => 1, 'case' => 'Normal']);

    $workflow->refresh()->start();

    return compact('client', 'project', 'workflow', 'openTsr', 'nextTsr', 'a', 'b');
}

/** Count only the coordination reminders (ignore task_ready_to_close etc.). */
function coordDueCount(User $u): int
{
    return $u->fresh()->notifications()
        ->where('type', \App\Notifications\CoordinationCycleDueNotification::class)
        ->count();
}

// ============================================================
// Access guard
// ============================================================

test('engineers cannot view the coordination board', function () {
    coordFixture();
    $this->actingAs(coordEngineer())->get('/coordination')->assertForbidden();
});

test('admin sees a done task and its next task per project', function () {
    $f = coordFixture();
    $f['a']->update(['employee_status' => 'done']); // engineer finished → enters the decision queue

    $this->actingAs(coordAdmin())
        ->get('/coordination')
        ->assertOk()
        ->assertSee('Tower P')
        ->assertSee('Sales Meeting')   // the just-finished task (TSR name)
        ->assertSee('STRC. Design');   // next task in line
});

test('the board surfaces UNASSIGNED active work for assignment, but hides assigned in-progress work', function () {
    $f = coordFixture(); // task A is in_progress and UNASSIGNED

    // Unassigned active leaf → surfaced so it can never be stranded.
    $rows = $this->actingAs(coordAdmin())->get('/coordination')->assertOk()->viewData('rows');
    $row  = collect($rows)->firstWhere('project', 'Tower P');
    expect($row)->not->toBeNull();
    expect($row['needs_assignment'])->toBeTrue();
    expect($row['ready'])->toBeFalse();

    // Once owned (engineer working, not yet done) → hidden; not a decision yet.
    $f['a']->update(['assigned_to' => coordEngineer()->id]);
    $rows2 = $this->actingAs(coordAdmin())->get('/coordination')->assertOk()->viewData('rows');
    expect(collect($rows2)->firstWhere('project', 'Tower P'))->toBeNull();
});

// ============================================================
// Next-task PRE-ASSIGNMENT units (assign the next phase, or its children)
// ============================================================

test('the next task is offered as a single assignable unit when it has no subtasks', function () {
    $f = coordFixture();
    $f['a']->update(['employee_status' => 'done']); // surfaces the row in the decision queue

    $rows = $this->actingAs(coordAdmin())->get('/coordination')->assertOk()->viewData('rows');
    $row  = collect($rows)->firstWhere('project', 'Tower P');

    expect($row)->not->toBeNull();
    expect($row['next_units'])->toHaveCount(1);
    expect($row['next_units'][0]['unit_id'])->toBe($f['b']->id);
    expect($row['next_units'][0]['is_subtask'])->toBeFalse();
});

/** A live project whose CURRENT open phase owns $n parallel subtasks (all open, unassigned). */
function phaseWithOpenSubtasks(int $n = 3): array
{
    $client  = ClientModel::create(['name' => 'Acme']);
    $project = Project::create(['client_id' => $client->id, 'name' => 'Multi P', 'status' => 'in_progress', 'lod' => '300', 'area' => 400, 'priority' => 'standard']);
    $tsr     = Tsr::create(['name' => 'Phase', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 9, 'case' => 'Normal']);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'pending']);
    $phase   = WorkflowTask::create(['workflow_id' => $workflow->id, 'name' => 'Phase', 'tsr_id' => $tsr->id, 'order' => 0, 'case' => 'Normal']);

    $subs = [];
    for ($i = 1; $i <= $n; $i++) {
        $subs[$i] = Subtask::create(['task_id' => $phase->id, 'tsr_id' => $tsr->id, 'name' => "S{$i}", 'order' => $i, 'case' => 'Normal', 'status' => 'locked']);
    }
    $workflow->refresh()->start(); // opens the phase → opens every subtask in parallel

    return compact('project', 'workflow', 'phase', 'subs');
}

test('a phase with multiple parallel subtasks surfaces ALL of them for assignment (not just the first)', function () {
    $f = phaseWithOpenSubtasks(3);

    $rows = $this->actingAs(coordAdmin())->get('/coordination')->assertOk()->viewData('rows');
    $projectRows = collect($rows)->where('project', 'Multi P')->values();

    expect($projectRows)->toHaveCount(3); // the bug: only 1 used to show
    expect($projectRows->pluck('unit_id')->all())
        ->toContain($f['subs'][1]->id)->toContain($f['subs'][2]->id)->toContain($f['subs'][3]->id);
    expect($projectRows->every(fn ($r) => $r['is_subtask'] && $r['needs_assignment']))->toBeTrue();
});

test('a disabled subtask drops off the board; its siblings still show', function () {
    $f = phaseWithOpenSubtasks(3);
    $f['subs'][2]->fresh()->skip(); // disable one subtask

    $rows = $this->actingAs(coordAdmin())->get('/coordination')->assertOk()->viewData('rows');
    $ids  = collect($rows)->where('project', 'Multi P')->pluck('unit_id')->all();

    expect($ids)->toHaveCount(2);
    expect($ids)->toContain($f['subs'][1]->id)->toContain($f['subs'][3]->id);
    expect($ids)->not->toContain($f['subs'][2]->id); // the disabled one is gone
});

test('a next task with subtasks offers its CHILDREN for assignment, never the parent phase', function () {
    $f = coordFixture();
    $f['a']->update(['employee_status' => 'done']); // surfaces the row in the decision queue
    // The next phase (B) owns two subtasks — the units we actually assign.
    $s1 = \App\Models\Subtask::create(['task_id' => $f['b']->id, 'tsr_id' => $f['nextTsr']->id, 'name' => 'B-1', 'order' => 0, 'case' => 'Normal', 'status' => 'locked']);
    $s2 = \App\Models\Subtask::create(['task_id' => $f['b']->id, 'tsr_id' => $f['nextTsr']->id, 'name' => 'B-2', 'order' => 1, 'case' => 'Normal', 'status' => 'locked']);

    $rows = $this->actingAs(coordAdmin())->get('/coordination')->assertOk()->viewData('rows');
    $row  = collect($rows)->firstWhere('project', 'Tower P');

    $unitIds = collect($row['next_units'])->pluck('unit_id')->all();
    expect($row['next_units'])->toHaveCount(2);
    expect($unitIds)->toContain($s1->id)->toContain($s2->id);
    expect($unitIds)->not->toContain($f['b']->id);          // never the container phase
    expect(collect($row['next_units'])->every(fn ($u) => $u['is_subtask'] === true))->toBeTrue();
});

test('delayStats carries each employee average delay per TSR (drives the best-first picker)', function () {
    $eng    = coordEngineer();
    $tsr    = Tsr::create(['name' => 'Survey', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'case' => 'Normal']);
    $client = ClientModel::create(['name' => 'D']);
    $proj   = Project::create(['client_id' => $client->id, 'name' => 'DP', 'status' => 'in_progress', 'lod' => '300', 'area' => 400, 'priority' => 'standard']);
    $wf     = Workflow::create(['project_id' => $proj->id, 'name' => 'W', 'status' => 'in_progress']);

    // Two DONE tasks of this TSR by the engineer: delays 2 and 4 → avg 3.0.
    // forceFill + saveQuietly so the scheduler cascade doesn't recompute S.
    foreach ([2, 4] as $i => $d) {
        $t = WorkflowTask::create(['workflow_id' => $wf->id, 'name' => "T{$i}", 'tsr_id' => $tsr->id, 'case' => 'Normal', 'assigned_to' => $eng->id, 'status' => 'done']);
        $t->forceFill(['delay_working_days' => $d])->saveQuietly();
    }

    $stats = $this->actingAs(coordAdmin())->get('/coordination')->assertOk()->viewData('delayStats');

    expect($stats[(string) $tsr->id][(string) $eng->id]['avg'])->toBe(3.0);
    expect($stats[(string) $tsr->id][(string) $eng->id]['count'])->toBe(2);
});

// ============================================================
// Manual "sent" flag rides the existing task PATCH (admin/PM only)
// ============================================================

test('admin can toggle coordination_sent without rescheduling', function () {
    $f = coordFixture();

    // Capture the schedule fields so we can assert the flag didn't disturb them.
    $before = $f['a']->fresh()->only(['client_expected_finish', 'actual_expected_finish', 'expected_hours']);

    $this->actingAs(coordAdmin())
        ->patchJson("/tasks/{$f['a']->id}", ['coordination_sent' => true])
        ->assertOk();

    $a = $f['a']->fresh();
    expect($a->coordination_sent)->toBeTrue();
    expect($a->only(['client_expected_finish', 'actual_expected_finish', 'expected_hours']))->toEqual($before);
});

test('an engineer cannot flip coordination_sent', function () {
    $f = coordFixture();
    $eng = coordEngineer();
    // Put the engineer on the task so they pass the assignee gate, then try.
    $f['a']->fresh()->update(['assigned_to' => $eng->id]);

    // Their branch only accepts employee_status — coordination_sent alone is a
    // missing-required-field 422, so the flag never lands.
    $this->actingAs($eng)
        ->patchJson("/tasks/{$f['a']->id}", ['coordination_sent' => true])
        ->assertStatus(422);

    expect($f['a']->fresh()->coordination_sent)->toBeFalse();
});

// ============================================================
// Recurring reminder command
// ============================================================

test('no reminder fires until the engineer marks the task done', function () {
    $f = coordFixture(cycle: 2);
    $admin = coordAdmin();
    coordPm();

    // Task open for ages, but the engineer hasn't finished (employee_status=to_do).
    $f['a']->fresh()->forceFill(['opened_at' => Carbon::now()->subDays(30)])->saveQuietly();
    $this->artisan('coordination:notify-cycles')->assertExitCode(0);
    expect(coordDueCount($admin))->toBe(0);

    // Engineer marks done → the model stamps employee_done_at.
    $f['a']->fresh()->update(['employee_status' => 'done']);
    expect($f['a']->fresh()->employee_done_at)->not->toBeNull();

    // Just finished → still inside the cycle, not due yet.
    $this->artisan('coordination:notify-cycles')->assertExitCode(0);
    expect(coordDueCount($admin))->toBe(0);

    // Age the engineer-done time past the cycle → now it fires.
    $f['a']->fresh()->forceFill(['employee_done_at' => Carbon::now()->subDays(3)])->saveQuietly();
    $this->artisan('coordination:notify-cycles')->assertExitCode(0);
    expect(coordDueCount($admin))->toBe(1);
});

test('coordination:notify-cycles pings admin + pm once the engineer-done cycle elapses, then re-anchors', function () {
    $f = coordFixture(cycle: 2);
    $admin = coordAdmin();
    $pm    = coordPm();

    // Engineer finished 5 days ago; manager hasn't signed off. Quiet write so
    // we set the anchor precisely (and skip the one-shot ready-to-close ping).
    $f['a']->fresh()->forceFill([
        'employee_status'          => 'done',
        'employee_done_at'         => Carbon::now()->subDays(5),
        'coordination_notified_at' => null,
    ])->saveQuietly();

    $this->artisan('coordination:notify-cycles')->assertExitCode(0);

    expect(coordDueCount($admin))->toBe(1);
    expect(coordDueCount($pm))->toBe(1);
    expect($f['a']->fresh()->coordination_notified_at)->not->toBeNull();

    // Same-day re-run must not re-fire (anchor just moved to now).
    $this->artisan('coordination:notify-cycles')->assertExitCode(0);
    expect(coordDueCount($admin))->toBe(1);

    // One more cycle later → it recurs.
    Carbon::setTestNow(Carbon::now()->addDays(3));
    $this->artisan('coordination:notify-cycles')->assertExitCode(0);
    expect(coordDueCount($admin))->toBe(2);
    Carbon::setTestNow();
});

test('a TSR with no notification_cycle never reminds', function () {
    $f = coordFixture(cycle: 2);
    $admin = coordAdmin();

    // Engineer done + aged, but no cycle on the TSR → nothing should fire.
    $f['openTsr']->update(['notification_cycle' => null]);
    $f['a']->fresh()->forceFill(['employee_status' => 'done', 'employee_done_at' => Carbon::now()->subDays(30)])->saveQuietly();

    $this->artisan('coordination:notify-cycles')->assertExitCode(0);
    expect(coordDueCount($admin))->toBe(0);
});

test('a held project is excluded from reminders', function () {
    $f = coordFixture(cycle: 2);
    $admin = coordAdmin();
    coordPm();

    // Engineer done + aged, but the project is frozen → excluded.
    $f['a']->fresh()->forceFill(['employee_status' => 'done', 'employee_done_at' => Carbon::now()->subDays(5)])->saveQuietly();
    $f['project']->fresh()->forceFill(['status' => 'hold'])->saveQuietly();

    $this->artisan('coordination:notify-cycles')->assertExitCode(0);
    expect(coordDueCount($admin))->toBe(0);
});

test('the model stamps and clears employee_done_at as employee_status changes', function () {
    $f = coordFixture(cycle: 2);

    $a = $f['a']->fresh();
    expect($a->employee_done_at)->toBeNull();

    $a->update(['employee_status' => 'done']);
    expect($f['a']->fresh()->employee_done_at)->not->toBeNull();

    // Flipping back to in_progress clears the anchor.
    $f['a']->fresh()->update(['employee_status' => 'in_progress']);
    expect($f['a']->fresh()->employee_done_at)->toBeNull();
});

test('a reopened-then-re-done unit waits a fresh cycle (no stale-anchor nag)', function () {
    $f = coordFixture(cycle: 2);
    $admin = coordAdmin();
    coordPm();

    // Engineer done a cycle ago → the command fires once and anchors notified_at.
    $f['a']->fresh()->forceFill([
        'employee_status'          => 'done',
        'employee_done_at'         => Carbon::now()->subDays(5),
        'coordination_notified_at' => null,
    ])->saveQuietly();
    $this->artisan('coordination:notify-cycles')->assertExitCode(0);
    expect(coordDueCount($admin))->toBe(1);
    expect($f['a']->fresh()->coordination_notified_at)->not->toBeNull();

    // Manager reopens in place → the saving hook must clear BOTH anchors.
    $f['a']->fresh()->update(['employee_status' => 'in_progress']);
    expect($f['a']->fresh()->employee_done_at)->toBeNull();
    expect($f['a']->fresh()->coordination_notified_at)->toBeNull();

    // Engineer re-marks done today → fresh anchor, no stale notified_at to win.
    $f['a']->fresh()->update(['employee_status' => 'done']);

    // Must NOT nag again the same day — the fresh cycle only just started.
    $this->artisan('coordination:notify-cycles')->assertExitCode(0);
    expect(coordDueCount($admin))->toBe(1);

    // After a full fresh cycle it nags again.
    Carbon::setTestNow(Carbon::now()->addDays(3));
    $this->artisan('coordination:notify-cycles')->assertExitCode(0);
    expect(coordDueCount($admin))->toBe(2);
    Carbon::setTestNow();
});
