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

/**
 * /tasks/reorder is the drag-and-drop backend. It validates that every
 * id in the payload belongs to the named assignee in workflow_tasks.
 * Previously the sheet's JS filter excluded subtask rows but not the
 * newer ad-hoc-task rows, so dragging within a queue that contained
 * extras blew up with "One or more tasks do not belong to this assignee".
 */
function reorderFixture(): array
{
    $admin = User::create([
        'name' => 'Admin', 'email' => 'a_' . uniqid() . '@x.test',
        'password' => 'x', 'role' => 'admin',
    ]);
    $eng = User::create([
        'name' => 'Eng', 'email' => 'e_' . uniqid() . '@x.test',
        'password' => 'x', 'role' => 'engineer',
    ]);
    $client = ClientModel::create(['name' => 'C', 'priority' => 'standard']);
    $project = Project::create([
        'client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress',
        'lod' => '300', 'area' => 400, 'priority' => 'standard',
    ]);
    $workflow = Workflow::create(['project_id' => $project->id, 'name' => 'W', 'status' => 'in_progress']);
    $tsr = Tsr::create(['name' => 'X', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'case' => 'Normal']);

    $t1 = WorkflowTask::create([
        'workflow_id' => $workflow->id, 'name' => 'T1', 'tsr_id' => $tsr->id,
        'case' => 'Normal', 'assigned_to' => $eng->id, 'assigned_date' => '2026-05-04',
    ]);
    $t2 = WorkflowTask::create([
        'workflow_id' => $workflow->id, 'name' => 'T2', 'tsr_id' => $tsr->id,
        'case' => 'Normal', 'assigned_to' => $eng->id, 'assigned_date' => '2026-05-05',
    ]);

    return compact('admin', 'eng', 'workflow', 't1', 't2');
}

test('admin can reorder a clean queue (two workflow tasks)', function () {
    $f = reorderFixture();
    $this->actingAs($f['admin'])
        ->postJson('/tasks/reorder', [
            'assignee_id' => $f['eng']->id,
            'task_ids'    => [$f['t2']->id, $f['t1']->id], // swap order
        ])
        ->assertOk()
        ->assertJson(['ok' => true, 'count' => 2]);

    expect((int) $f['t2']->fresh()->queue_order)->toBe(1);
    expect((int) $f['t1']->fresh()->queue_order)->toBe(2);
});

test('reorder rejects task_ids belonging to a different assignee', function () {
    $f = reorderFixture();
    $other = User::create([
        'name' => 'O', 'email' => 'o_' . uniqid() . '@x.test',
        'password' => 'x', 'role' => 'engineer',
    ]);

    $this->actingAs($f['admin'])
        ->postJson('/tasks/reorder', [
            'assignee_id' => $other->id,             // ← wrong owner
            'task_ids'    => [$f['t1']->id, $f['t2']->id],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['task_ids']);
});

test('reorder rejects mixed payload containing an ad-hoc-task id (the bug the user hit)', function () {
    // The original bug: the sheet's JS filter excluded `is_subtask` but
    // not `is_extra`, so the drag handler shipped an AdHocTask id in
    // task_ids[]. The backend looked it up in workflow_tasks and either
    // missed it or matched the wrong row (numeric id collision across
    // two unrelated tables) — both cases throw the validation error.
    $f = reorderFixture();
    $extra = AdHocTask::create([
        'name' => 'side errand', 'hours' => 1,
        'assigned_to' => $f['eng']->id, 'assigned_date' => '2026-05-06',
    ]);

    $this->actingAs($f['admin'])
        ->postJson('/tasks/reorder', [
            'assignee_id' => $f['eng']->id,
            'task_ids'    => [$f['t1']->id, $f['t2']->id, $extra->id],
        ])
        ->assertStatus(422);
});

test('engineer cannot reorder anyone\'s queue (admin/pm only)', function () {
    $f = reorderFixture();
    $this->actingAs($f['eng'])
        ->postJson('/tasks/reorder', [
            'assignee_id' => $f['eng']->id,
            'task_ids'    => [$f['t1']->id, $f['t2']->id],
        ])
        ->assertForbidden();
});
