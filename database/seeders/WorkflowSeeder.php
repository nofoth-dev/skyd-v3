<?php

namespace Database\Seeders;

use App\Models\Project;
use App\Models\TaskCaseRequest;
use App\Models\Tsr;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Models\WorkflowTemplate;
use Illuminate\Database\Seeder;

class WorkflowSeeder extends Seeder
{
    /**
     * Seeds one workflow per main project by applying the firm's single "Gold"
     * template, then assigning each materialised task to a sensible person. The
     * template owns the task list + DAG (and the TSR catalog owns the subtasks
     * that materialise under the phase tasks); this seeder owns demo-state
     * polish (who's doing what, when, which task is in_progress, which has a
     * pending case-change request waiting for /approvals).
     *
     *   Acme Studio Loft       → Gold template
     *   Nile Townhouse         → Gold template + pending case request
     *   Sahara Family Compound → Gold template
     *
     * Acme Advisory Retainer is intentionally left without a workflow so the
     * SeederTest area=-1 KPI test can spin one up ad-hoc.
     */
    public function run(): void
    {
        $users = User::all()->keyBy('email');

        $pm        = $users->get('nawar@skyd.om');
        $eman      = $users->get('eman@skyd.om');
        $khadija   = $users->get('khadija@skyd.om');
        $mahmoud   = $users->get('mahmoud@skyd.om');
        $sirine    = $users->get('sirine@skyd.om');
        $rayan     = $users->get('rayan@skyd.om');
        $layla     = $users->get('layla@skyd.om');
        $accountant = $users->first(fn (User $u) => $u->role === 'accountant');
        $engineers = collect([$eman, $khadija, $mahmoud, $sirine, $rayan, $layla])->filter()->values();

        $byTemplate = [
            'Acme Studio Loft'       => 'Gold',
            'Nile Townhouse'         => 'Gold',
            'Sahara Family Compound' => 'Gold',
        ];

        foreach (Project::all() as $project) {
            $templateName = $byTemplate[$project->name] ?? null;
            if (! $templateName) {
                continue; // Advisory Retainer + anything else: no workflow.
            }

            $existing = Workflow::where('project_id', $project->id)->first();
            if ($existing) {
                continue; // re-seed: skip projects that already have a workflow.
            }

            $template = WorkflowTemplate::where('name', $templateName)->first();
            if (! $template) {
                continue;
            }

            $workflow = $template->applyToProject($project);

            $this->assignTasks($workflow, $project, $pm, $engineers, $accountant);

            // The Nile Townhouse demo gets a pending case-change request so the
            // /approvals page has something to render for admin/PM users.
            if ($project->name === 'Nile Townhouse' && $eman) {
                $this->seedPendingCaseRequest($workflow, $eman);
            }

            // Nudge one task into "in_progress" per workflow so the sheet
            // / dashboard has live work to show on the seed.
            $this->markFirstOpenInProgress($workflow);
        }
    }

    /**
     * Assigns every task in the workflow. PM gets the contract / kick-off
     * style tasks (TSR method = Resp, or "Client Contract" / "Visit" /
     * "Moodboard" labels). Everything else round-robins across the engineers
     * starting from the project id so each project gets a different lead.
     */
    private function assignTasks(Workflow $workflow, Project $project, ?User $pm, $engineers, ?User $accountant = null): void
    {
        $base   = $project->start_date?->format('Y-m-d') ?? now()->format('Y-m-d');
        $tasks  = $workflow->tasks()->with('tsr')->orderBy('order')->get();
        $rotate = $project->id; // shift engineer-pick across projects

        $isPmTask = function (?Tsr $tsr, string $name): bool {
            if ($tsr && strcasecmp($tsr->method ?? '', 'Resp') === 0) return true;
            return str_contains(strtolower($name), 'contract')
                || str_contains(strtolower($name), 'meeting follow up');
        };

        foreach ($tasks as $i => $task) {
            $date = date('Y-m-d', strtotime($base . " +{$i} days"));

            // A phase with subtasks isn't assigned to one engineer — assignment
            // lives on its subtasks. Date it (for column P) and round-robin its
            // subtasks across the engineers.
            if ($task->subtasks()->exists()) {
                $task->update(['assigned_date' => $date]); // assignee stays null
                foreach ($task->subtasks()->orderBy('order')->get() as $j => $sub) {
                    $sub->update([
                        'assigned_to' => $engineers[($i + $j + $rotate) % max($engineers->count(), 1)]?->id,
                    ]);
                }
                continue;
            }

            // Accounting work (2nd/3ird Payment) goes to the accountant.
            if (strcasecmp($task->tsr?->method ?? '', 'accounting') === 0 && $accountant) {
                $task->update(['assigned_to' => $accountant->id, 'assigned_date' => $date]);
                continue;
            }

            $assignee = $isPmTask($task->tsr, (string) $task->name) && $pm
                ? $pm
                : $engineers[($i + $rotate) % max($engineers->count(), 1)] ?? null;

            $task->update([
                'assigned_to'   => $assignee?->id,
                'assigned_date' => $date,
            ]);
        }
    }

    /**
     * Promotes the first 'open' task to 'in_progress' so the demo has
     * obvious live work. Idempotent — re-running over an in_progress flow
     * is a no-op (the first task is no longer "open").
     */
    private function markFirstOpenInProgress(Workflow $workflow): void
    {
        $task = $workflow->tasks()->where('status', 'open')->orderBy('order')->first();
        if (! $task) return;

        $task->update([
            'status'          => 'in_progress',
            'employee_status' => 'in_progress',
            'started_at'      => now(),
        ]);
    }

    /**
     * Stages a pending case-change request on the workflow's first non-Resp
     * technical task. Exercises the /approvals flow for admin/PM.
     */
    private function seedPendingCaseRequest(Workflow $workflow, User $engineer): void
    {
        $task = $workflow->tasks()
            ->whereHas('tsr', fn ($q) => $q->where('method', '!=', 'Resp'))
            ->orderBy('order')
            ->first();

        if (! $task) return;

        TaskCaseRequest::create([
            'task_id'      => $task->id,
            'requested_by' => $engineer->id,
            'from_case'    => 'Normal',
            'to_case'      => 'edit',
            'reason'       => 'Client revised the massing brief after kick-off. Treating this as a scope edit, not a full redesign.',
            'status'       => 'pending',
        ]);
    }
}
