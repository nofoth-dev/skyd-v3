<?php

use App\Models\Project;
use App\Models\Tsr;
use App\Models\User;
use App\Models\WorkflowTemplate;
use App\Models\WorkflowTemplateTask;
use App\Models\client as ClientModel;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Project creation now demands a workflow template — blank workflows
 * left projects in a half-set-up state with no tasks, "hold" status,
 * and a useless "Start workflow" button. The controller rejects requests
 * without template_id; the modal disables Save until one is picked.
 */
function projectCreationFixture(): array
{
    $admin = User::create([
        'name' => 'Admin', 'email' => 'a_' . uniqid() . '@x.test',
        'password' => 'x', 'role' => 'admin',
    ]);
    $client = ClientModel::create(['name' => 'C']);
    $tsr = Tsr::create(['name' => 'PM', 'kind' => 'main', 'method' => 'Resp', 'expect_hours' => 8, 'case' => 'Normal']);

    $template = WorkflowTemplate::create(['name' => 'Diamond', 'is_active' => true]);
    WorkflowTemplateTask::create([
        'template_id' => $template->id, 'tsr_id' => $tsr->id,
        'name' => 'PM Oversight', 'order' => 0,
    ]);

    return compact('admin', 'client', 'template');
}

test('project creation requires a template_id', function () {
    $f = projectCreationFixture();
    $this->actingAs($f['admin'])
        ->postJson('/projects', [
            'client_id' => $f['client']->id,
            'name'      => 'Oasis Tower',
            'lod'       => '400',
            'area'      => 500,
            // no template_id
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['template_id']);
});

test('project creation succeeds with a valid template_id and immediately runs the workflow', function () {
    $f = projectCreationFixture();
    $this->actingAs($f['admin'])
        ->postJson('/projects', [
            'client_id'   => $f['client']->id,
            'name'        => 'Oasis Tower',
            'lod'         => '400',
            'area'        => 500,
            'priority'    => 'standard',
            'start_date'  => '2026-07-01', // a start_date opens + starts the workflow now
            'template_id' => $f['template']->id,
        ])
        ->assertCreated();

    $project = Project::where('name', 'Oasis Tower')->first();
    expect($project)->not->toBeNull();
    expect($project->workflow)->not->toBeNull('workflow should have been created from the template');
    expect($project->workflow->tasks()->count())->toBe(1);
    expect($project->workflow->template_id)->toBe($f['template']->id);
    expect($project->workflow->status)->toBe('in_progress'); // applyToProject runs start()
    expect($project->status)->toBe('in_progress');           // Workflow::saved promoted from hold
});

test('project creation rejects a fake template_id', function () {
    $f = projectCreationFixture();
    $this->actingAs($f['admin'])
        ->postJson('/projects', [
            'client_id'   => $f['client']->id,
            'name'        => 'Bad Template',
            'template_id' => 999999,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['template_id']);
});
