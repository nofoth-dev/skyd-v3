<?php

use App\Models\Project;
use App\Models\Tsr;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Models\WorkflowTemplate;
use App\Models\WorkflowTemplateTask;
use App\Models\client as ClientModel;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Regression: applying a template used to fail with
 *   "Unknown column 'parent_id' in 'where clause'"
 * because Workflow::rootTasks() and WorkflowController::show both filtered
 * by a column that was dropped when subtasks moved to their own table.
 * Plus: starting an empty workflow used to silently transition to
 * in_progress with zero work to do.
 */
function templateApplyFixture(): array
{
    $client = ClientModel::create(['name' => 'Acme']);
    $project = Project::create([
        'client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress',
        'lod' => '300', 'area' => 400, 'priority' => 'standard',
        // A start_date makes applyToProject open + start the workflow immediately
        // (no start_date → the workflow materialises locked until one is set).
        'start_date' => '2026-07-01',
    ]);

    $tsr1 = Tsr::create(['name' => 'PM Oversight', 'kind' => 'main', 'method' => 'Resp', 'expect_hours' => 8, 'case' => 'Normal']);
    $tsr2 = Tsr::create(['name' => 'STRC. Design', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 120, 'case' => 'Normal']);

    $template = WorkflowTemplate::create(['name' => 'Diamond', 'is_active' => true]);
    WorkflowTemplateTask::create(['template_id' => $template->id, 'tsr_id' => $tsr1->id, 'name' => 'PM Oversight', 'order' => 0]);
    WorkflowTemplateTask::create(['template_id' => $template->id, 'tsr_id' => $tsr2->id, 'name' => 'STRC. Design', 'order' => 1]);

    return compact('client', 'project', 'template', 'tsr1', 'tsr2');
}

test('applyToProject completes without throwing — rootTasks query no longer references dropped parent_id', function () {
    $f = templateApplyFixture();

    $workflow = $f['template']->applyToProject($f['project']);

    expect($workflow)->toBeInstanceOf(Workflow::class);
    expect($workflow->status)->toBe('in_progress'); // start() ran successfully
    expect($workflow->tasks()->count())->toBe(2);   // both template tasks materialised
});

test('applying template auto-promotes Project from hold to in_progress', function () {
    $f = templateApplyFixture();
    // The Project::saving hook snaps in_progress → hold on initial INSERT
    // (no workflow yet).
    expect($f['project']->fresh()->status)->toBe('hold');

    $f['template']->applyToProject($f['project']);

    // Workflow::start() fires the Workflow::saved hook which bumps the
    // project back up to in_progress.
    expect($f['project']->fresh()->status)->toBe('in_progress');
});

test('no start_date materialises the workflow LOCKED; setting start_date opens + auto-starts the first task', function () {
    $client  = ClientModel::create(['name' => 'NoDate']);
    $project = Project::create([
        'client_id' => $client->id, 'name' => 'P2', 'status' => 'in_progress',
        'lod' => '300', 'area' => 400, 'priority' => 'standard',
        // deliberately NO start_date
    ]);
    $tsr = Tsr::create(['name' => 'Solo', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'case' => 'Normal']);
    $tpl = WorkflowTemplate::create(['name' => 'Bronze', 'is_active' => true]);
    WorkflowTemplateTask::create(['template_id' => $tpl->id, 'tsr_id' => $tsr->id, 'name' => 'Solo', 'order' => 0]);

    $workflow = $tpl->applyToProject($project);

    // Mirror the controller: a workflow-less project snaps to `hold` in
    // Project::saving, and the create/convert/apply controllers un-snap it
    // back to in_progress once the workflow exists. Without this the project
    // sits in `hold`, and setting a start_date on a held project is (correctly)
    // refused — the Project::updated hook won't start a frozen workflow.
    $project->refresh();
    if ($project->status === 'hold') {
        $project->update(['status' => 'in_progress']);
    }

    // No start_date → the workflow waits, every task locked.
    expect($workflow->fresh()->status)->toBe('pending');
    expect($workflow->tasks()->where('status', 'locked')->count())->toBe(1);

    // Selecting a start_date is the ONLY trigger — it starts the workflow and
    // the first task auto-starts (in_progress), no manual Start button.
    $project->update(['start_date' => '2026-07-01']);

    expect($workflow->fresh()->status)->toBe('in_progress');
    expect($workflow->tasks()->first()->fresh()->status)->toBe('in_progress');
});

test('starting an empty workflow throws DomainException with a useful message', function () {
    $f = templateApplyFixture();
    $workflow = Workflow::create([
        'project_id' => $f['project']->id,
        'name'       => 'Empty',
        'status'     => 'pending',
    ]);

    expect(fn () => $workflow->start())
        ->toThrow(\DomainException::class, 'no tasks');

    // Status should still be pending — the guard kicks in before the update.
    expect($workflow->fresh()->status)->toBe('pending');
});

test('Project saving hook keeps status hold while no workflow exists, then up to in_progress when workflow starts', function () {
    $client = ClientModel::create(['name' => 'X']);

    // Try to create a project as "in_progress" with no workflow → snapped to hold.
    $project = Project::create([
        'client_id' => $client->id, 'name' => 'P', 'status' => 'in_progress',
        'lod' => '300', 'area' => 400, 'priority' => 'standard',
    ]);
    expect($project->fresh()->status)->toBe('hold');

    // Now build a workflow with at least one task so start() doesn't bail.
    $tsr = Tsr::create(['name' => 'T', 'kind' => 'main', 'method' => 'waterfall', 'expect_hours' => 8, 'case' => 'Normal']);
    $workflow = Workflow::create([
        'project_id' => $project->id, 'name' => 'W', 'status' => 'pending',
    ]);
    WorkflowTask::create([
        'workflow_id' => $workflow->id, 'name' => 'PM', 'tsr_id' => $tsr->id, 'case' => 'Normal',
    ]);

    $workflow->refresh()->start();

    expect($project->fresh()->status)->toBe('in_progress');
    expect($workflow->fresh()->status)->toBe('in_progress');
});

test('rootTasks query no longer references parent_id', function () {
    // The SQL Workflow::rootTasks() generates used to be:
    //   ...workflow_id = ? and parent_id is null order by `order` asc
    // Now it should be the simpler:
    //   ...workflow_id = ? order by `order` asc
    $f = templateApplyFixture();
    $workflow = Workflow::create([
        'project_id' => $f['project']->id, 'name' => 'W', 'status' => 'pending',
    ]);
    $sql = $workflow->rootTasks()->toSql();
    expect($sql)->not->toContain('parent_id');
});
