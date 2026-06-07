<?php

use App\Models\Project;
use App\Models\Tsr;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Models\client as ClientModel;
use App\Services\TaskScheduler;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Build a full project + workflow + assignee + task chain ready for the
 * scheduler. Returns the task so tests can mutate or chain more on top.
 */
function scheduledTask(array $overrides = []): WorkflowTask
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
        'password' => bcrypt('x'),
        'role'     => 'engineer',
    ]);
    $tsr = Tsr::create([
        'name'         => 'Default TSR',
        'kind'         => 'main',
        'method'       => 'waterfall',
        'expect_hours' => 8,   // 1 working day at the configured 09-17 calendar
        'case'         => 'Normal',
    ]);

    return WorkflowTask::create([
        'workflow_id'   => $workflow->id,
        'name'          => 'T',
        'tsr_id'        => $tsr->id,
        'case'          => 'Normal',
        'assigned_to'   => $user->id,
        'assigned_date' => '2026-05-04', // Monday
        ...$overrides,
    ]);
}

beforeEach(function () {
    $this->scheduler = TaskScheduler::fromConfig();
});

// ============================================================
// Column P (client expected finish)
// ============================================================
test('P = assigned_date + K working hours (Mon 8h = Mon 17:00)', function () {
    $task = scheduledTask();
    // expected_hours filled via creating hook: 8 × 1.0 × 1.0 = 8
    expect((float) $task->expected_hours)->toBe(8.0);
    $p = $this->scheduler->clientExpectedFinish($task);
    expect($p->toDateTimeString())->toBe('2026-05-04 17:00:00');
});

test('P with 16h client hours spans to next working day', function () {
    // edit case: 8 × 0.27 = 2.16 → not enough. Use baseline 16h instead.
    $tsr = Tsr::create(['name' => 'Big', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 16, 'case' => 'Normal']);
    $task = scheduledTask(['tsr_id' => $tsr->id]);
    // K = 16 × 1.0 × 1.0 = 16h → Mon 09:00 + 16h = Tue 17:00
    expect($this->scheduler->clientExpectedFinish($task)->toDateTimeString())->toBe('2026-05-05 17:00:00');
});

test('P is null when assigned_date is missing', function () {
    // Assigning an engineer auto-stamps a date now, so only an UNASSIGNED task
    // can have no date — drop both to hit the no-date branch.
    $task = scheduledTask(['assigned_to' => null, 'assigned_date' => null]);
    expect($this->scheduler->clientExpectedFinish($task))->toBeNull();
});

// ============================================================
// Column Q (engineer-actual finish, chained)
// ============================================================
test('Q first task starts from max(evaluation_start, assigned_date)', function () {
    // assigned_date 2026-05-04 (Mon) is after evaluation_start (2026-05-01), so
    // Q is floored at the assigned date — Q never precedes the hand-over.
    // Mon 09:00 + 8h = Mon 17:00.
    $task = scheduledTask();
    expect($task->actual_expected_finish?->toDateTimeString())->toBe('2026-05-04 17:00:00');
});

test('Q second task in queue chains from later of previous Q and its assigned date', function () {
    $t1 = scheduledTask();
    // Second task for the same assignee — queue chains, but its own assigned
    // date (Tue 2026-05-05) is later than t1's finish (Mon 17:00), so it floors
    // to Tue 09:00 + 8h = Tue 17:00.
    $t2 = scheduledTask([
        'assigned_to'   => $t1->assigned_to,
        'assigned_date' => '2026-05-05',
    ]);
    $t2->refresh();
    expect($t2->actual_expected_finish?->toDateTimeString())->toBe('2026-05-05 17:00:00');
});

test('Q uses LOD × area when computing actual hours', function () {
    // Build a project with LOD 400 × area 600 = 1.15 × 1.31 = 1.5065
    // K = 8h, actual hours = 8 × 1.5065 = 12.052h
    // From assigned Mon 09:00 + 12h = 8h fills Mon, then 4h on Tue → Tue 13:00.
    $client = ClientModel::create(['name' => 'C']);
    $project = Project::create([
        'client_id' => $client->id,
        'name' => 'P', 'status' => 'in_progress',
        'lod' => '400', 'area' => 600, 'priority' => 'standard',
    ]);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'in_progress']);
    $user = User::create(['name' => 'E', 'email' => 'e_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'engineer']);
    $tsr = Tsr::create(['name' => 'X', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'case' => 'Normal']);
    $task = WorkflowTask::create([
        'workflow_id' => $workflow->id, 'name' => 'T', 'tsr_id' => $tsr->id, 'case' => 'Normal',
        'assigned_to' => $user->id, 'assigned_date' => '2026-05-04',
    ]);
    // ≈ 12.05h from the assigned date (Mon 2026-05-04 09:00) → 8h fills Mon,
    // 4.05h spills into the next working day (Tue 13:03).
    $q = $task->fresh()->actual_expected_finish;
    expect($q->format('Y-m-d'))->toBe('2026-05-05')
        ->and($q->hour)->toBeGreaterThanOrEqual(13)
        ->and($q->hour)->toBeLessThanOrEqual(14);
});

test('Q for Resp method consumes no time (returns previous chain end snapped)', function () {
    $respTsr = Tsr::create(['name' => 'Resp', 'kind' => 'main', 'method' => 'Resp', 'expect_hours' => 8, 'case' => 'Normal']);
    $task = scheduledTask(['tsr_id' => $respTsr->id]);
    // Chain start floors at the assigned date (Mon 09:00); Resp adds 0 hours,
    // so Q = Mon 09:00.
    expect($task->fresh()->actual_expected_finish?->toDateTimeString())->toBe('2026-05-04 09:00:00');
});

test('Q is null when task has no assignee', function () {
    $client = ClientModel::create(['name' => 'C']);
    $project = Project::create(['client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress', 'lod' => '300', 'area' => 400, 'priority' => 'standard']);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W']);
    $tsr = Tsr::create(['name' => 'X', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'case' => 'Normal']);
    $task = WorkflowTask::create([
        'workflow_id' => $workflow->id, 'name' => 'T', 'tsr_id' => $tsr->id, 'case' => 'Normal',
        'assigned_to' => null, 'assigned_date' => '2026-05-04',
    ]);
    expect($task->fresh()->actual_expected_finish)->toBeNull();
});

// ============================================================
// Column S (delay-to-client working days)
// ============================================================
test('S = 0 when actual matches client expected', function () {
    $task = scheduledTask();
    // For first task: P = Mon 17:00, Q = Sun 17:00, so workingDaysBetween(Mon, Sun) = -1.
    // workingDaysBetween counts from Mon → Sun (reverse), so this is negative.
    // We want to verify: with R = Mon 17:00, S = 0.
    $task->manual_override_finish = '2026-05-04 17:00';
    $task->save();
    $task->refresh();
    expect($task->delay_working_days)->toBe(0);
});

test('S is positive when finishing later than promised', function () {
    $task = scheduledTask();
    $task->manual_override_finish = '2026-05-05 17:00'; // 1 working day after P (Mon 17:00)
    $task->save();
    expect($task->fresh()->delay_working_days)->toBe(1);
});

test('S falls back to Q when R is missing', function () {
    // First task now floors Q at the assigned date too: P = Mon 17:00 and
    // Q = Mon 17:00 → workingDaysBetween = 0 (engineer projected to hit the
    // client deadline exactly).
    $task = scheduledTask();
    expect($task->fresh()->delay_working_days)->toBe(0);
});

// ============================================================
// Column T (delay-to-task ratio)
// ============================================================
test('T = 0 when R exactly equals Q', function () {
    $task = scheduledTask();
    $task->manual_override_finish = $task->actual_expected_finish;
    $task->save();
    expect($this->scheduler->delayToTaskRatio($task->fresh()))->toBeBetween(-0.01, 0.01);
});

test('T is null when R is missing', function () {
    $task = scheduledTask();
    expect($this->scheduler->delayToTaskRatio($task))->toBeNull();
});

test('T is null when method = Client Meeting', function () {
    $cmTsr = Tsr::create(['name' => 'CM', 'kind' => 'main', 'method' => 'Client Meeting', 'expect_hours' => 8, 'case' => 'Normal']);
    $task = scheduledTask(['tsr_id' => $cmTsr->id]);
    $task->manual_override_finish = '2026-05-06 17:00';
    $task->save();
    expect($this->scheduler->delayToTaskRatio($task->fresh()))->toBeNull();
});

// ============================================================
// recomputeAssigneeQueue
// ============================================================
test('queue recompute follows queue_order over assigned_date', function () {
    $t1 = scheduledTask(['assigned_date' => '2026-05-04']);
    $t2 = scheduledTask([
        'assigned_to'   => $t1->assigned_to,
        'assigned_date' => '2026-05-05',
    ]);

    // Drag-and-drop: put t2 BEFORE t1 in the queue.
    $t1->queue_order = 2;
    $t2->queue_order = 1;
    $t1->saveQuietly();
    $t2->saveQuietly();

    $this->scheduler->recomputeAssigneeQueue($t1->assigned_to);

    $t1->refresh();
    $t2->refresh();

    // t2 is now first; its chain floors at its own assigned date (Tue 09:00).
    // t1 is second; it can't start before t2 finishes (Tue 17:00) even though
    // t1 was assigned earlier (Mon) → Wed 17:00.
    expect($t2->actual_expected_finish?->toDateTimeString())->toBe('2026-05-05 17:00:00');
    expect($t1->actual_expected_finish?->toDateTimeString())->toBe('2026-05-06 17:00:00');
});
