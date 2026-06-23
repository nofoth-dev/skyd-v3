<?php

use App\Models\AdHocTask;
use App\Models\client as ClientModel;
use App\Models\Project;
use App\Models\Tsr;
use App\Models\User;
use App\Models\WorkflowTemplate;
use App\Models\WorkflowTemplateTask;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function managerUser(): User
{
    return User::create([
        'name' => 'PM', 'email' => 'pm_' . uniqid() . '@x.test',
        'password' => 'x', 'role' => 'pm',
    ]);
}

function goldTemplate(): WorkflowTemplate
{
    $tsr = Tsr::create([
        'name' => 'Design', 'kind' => 'main', 'method' => 'waterfall',
        'expect_hours' => 8, 'case' => 'Normal',
    ]);
    $tpl = WorkflowTemplate::create(['name' => 'Gold']);
    WorkflowTemplateTask::create([
        'template_id' => $tpl->id, 'tsr_id' => $tsr->id, 'name' => 'Design', 'order' => 1,
    ]);

    return $tpl;
}

// ============================================================
// Extra task → client / prospect linking
// ============================================================
test('clients default to status=client', function () {
    expect(ClientModel::create(['name' => 'Acme'])->status)->toBe('client');
});

test('extra task can link an existing client', function () {
    $client = ClientModel::create(['name' => 'Acme', 'status' => 'client']);

    $this->actingAs(managerUser())
        ->postJson('/ad-hoc-tasks', ['name' => 'Site visit', 'client_id' => $client->id, 'client_hours' => 2])
        ->assertCreated()
        ->assertJsonPath('client_id', $client->id)
        ->assertJsonPath('client.name', 'Acme')
        ->assertJsonPath('client.status', 'client');
});

test('extra task with new prospect details creates a prospect client and links it', function () {
    $this->actingAs(managerUser())
        ->postJson('/ad-hoc-tasks', [
            'name'             => 'Pitch task',
            'new_client_name'  => 'Maybe Co',
            'new_client_email' => 'hi@maybe.co',
            'client_hours'     => 1,
        ])
        ->assertCreated()
        ->assertJsonPath('client.name', 'Maybe Co')
        ->assertJsonPath('client.status', 'prospect');

    expect(ClientModel::where('name', 'Maybe Co')->where('status', 'prospect')->exists())->toBeTrue();
});

test('an existing client_id wins over inline new-prospect details', function () {
    $client = ClientModel::create(['name' => 'Real', 'status' => 'client']);

    $this->actingAs(managerUser())
        ->postJson('/ad-hoc-tasks', [
            'name' => 'x', 'client_id' => $client->id, 'new_client_name' => 'Ignored', 'client_hours' => 1,
        ])
        ->assertCreated()
        ->assertJsonPath('client_id', $client->id);

    expect(ClientModel::where('name', 'Ignored')->exists())->toBeFalse();
});

test('office extra (no client) stays unlinked', function () {
    $this->actingAs(managerUser())
        ->postJson('/ad-hoc-tasks', ['name' => 'Tidy archive', 'client_hours' => 1])
        ->assertCreated()
        ->assertJsonPath('client_id', null);
});

// ============================================================
// Prospect → client conversion
// ============================================================
test('converting a prospect creates a project+workflow from the template and flips status', function () {
    $prospect = ClientModel::create(['name' => 'Future Client', 'status' => 'prospect']);
    $tpl      = goldTemplate();

    $this->actingAs(managerUser())
        ->postJson("/clients/{$prospect->id}/convert", ['template_id' => $tpl->id, 'project_name' => 'FC Project'])
        ->assertCreated()
        ->assertJsonPath('client.status', 'client');

    expect($prospect->fresh()->status)->toBe('client');

    $project = Project::where('client_id', $prospect->id)->with('workflow.tasks')->first();
    expect($project)->not->toBeNull();
    expect($project->name)->toBe('FC Project');
    expect($project->workflow)->not->toBeNull();
    expect($project->workflow->tasks->count())->toBeGreaterThan(0);
    // Regression guard: the convert flow must promote the project out of the
    // transient `hold` it lands in pre-workflow — a converted prospect should
    // have a live, in-progress project, never one stuck on hold.
    expect($project->fresh()->status)->not->toBe('hold');
});

test('converting an already-real client is rejected (422)', function () {
    $client = ClientModel::create(['name' => 'Already', 'status' => 'client']);
    $tpl    = goldTemplate();

    $this->actingAs(managerUser())
        ->postJson("/clients/{$client->id}/convert", ['template_id' => $tpl->id])
        ->assertStatus(422);
});

test('convert requires a template', function () {
    $prospect = ClientModel::create(['name' => 'P', 'status' => 'prospect']);

    $this->actingAs(managerUser())
        ->postJson("/clients/{$prospect->id}/convert", [])
        ->assertStatus(422);
});

test('engineer cannot convert a prospect', function () {
    $eng      = User::create(['name' => 'E', 'email' => 'e_' . uniqid() . '@x.test', 'password' => 'x', 'role' => 'engineer']);
    $prospect = ClientModel::create(['name' => 'P', 'status' => 'prospect']);
    $tpl      = goldTemplate();

    $this->actingAs($eng)
        ->postJson("/clients/{$prospect->id}/convert", ['template_id' => $tpl->id])
        ->assertForbidden();
});

test('convert rejects a non-sentinel non-positive area (matches ProjectController guard)', function () {
    $prospect = ClientModel::create(['name' => 'P', 'status' => 'prospect']);
    $tpl      = goldTemplate();

    $this->actingAs(managerUser())
        ->postJson("/clients/{$prospect->id}/convert", ['template_id' => $tpl->id, 'area' => 0])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['area']);

    // -1 sentinel ("doesn't apply") is still accepted.
    $this->actingAs(managerUser())
        ->postJson("/clients/{$prospect->id}/convert", ['template_id' => $tpl->id, 'area' => -1])
        ->assertCreated();
});
