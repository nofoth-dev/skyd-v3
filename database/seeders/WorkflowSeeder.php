<?php

namespace Database\Seeders;

use App\Models\Project;
use App\Models\Subtask;
use App\Models\TaskCaseRequest;
use App\Models\Tsr;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use Illuminate\Database\Seeder;

class WorkflowSeeder extends Seeder
{
    public function run(): void
    {
        $users = User::all()->keyBy('email');
        $tsrs  = Tsr::all()->keyBy('name');

        // Email keys must match UserSeeder exactly — these are array lookups,
        // not SQL queries, so case + domain mismatches silently return null
        // and every seeded task ends up unassigned. Roster as of 2026-05-20:
        //   khaled → khadija   (engineer rename)
        //   sara   → nawar     (PM rename — Nawar also holds engineer secondary)
        //   omar   → abd.al.haleem  (finance rename)
        $eman    = $users->get('eman@skyd.om');
        $khaled  = $users->get('khadija@skyd.om');   // was khaled@skyd.om
        $layla   = $users->get('layla@skyd.om');
        $pm      = $users->get('nawar@skyd.om');     // was sara@skyd.om
        $omar    = $users->get('abd.al.haleem@skyd.om'); // was omar@skyd.om

        foreach (Project::all() as $project) {
            $existing = Workflow::where('project_id', $project->id)->first();
            if ($existing && $existing->tasks()->exists()) {
                continue;
            }

            match ($project->name) {
                'Acme HQ — Tower A'       => $this->seedAcmeFlat($project, $tsrs, $pm, $eman, $khaled, $omar),
                'Nile Heights — Phase 1'  => $this->seedNileWithCaseRequest($project, $tsrs, $pm, $eman, $khaled, $omar),
                'Sahara Villas'           => $this->seedSaharaPhased($project, $tsrs, $pm, $eman, $khaled, $layla, $omar),
                default                   => null,
            };
        }
    }

    /**
     * Acme — standard priority. Plain sequential chain, PM Oversight currently
     * open. Demonstrates the baseline flat workflow.
     */
    private function seedAcmeFlat(Project $project, $tsrs, $pm, $eman, $khaled, $omar): void
    {
        $workflow = $this->makeWorkflow($project, 'sequential');

        $chain = [
            ['tsr' => 'PM Oversight',   'assignee' => $pm,     'status' => 'open',        'employee' => 'in_progress'],
            ['tsr' => 'STRC. Design',   'assignee' => $eman,   'status' => 'locked',      'employee' => 'to_do'],
            ['tsr' => 'MEP / Arch 2-3', 'assignee' => $eman,   'status' => 'locked',      'employee' => 'to_do'],
            ['tsr' => 'Facade F / N.V', 'assignee' => $khaled, 'status' => 'locked',      'employee' => 'to_do'],
            ['tsr' => 'Land SH.D',      'assignee' => $khaled, 'status' => 'locked',      'employee' => 'to_do'],
            ['tsr' => 'Cost Estimate',  'assignee' => $omar,   'status' => 'locked',      'employee' => 'to_do'],
        ];

        foreach ($chain as $i => $row) {
            $this->makeTask($workflow->id, null, $tsrs->get($row['tsr']), $row, $i, '2026-05-04');
        }
    }

    /**
     * Nile — priority tier. PM Oversight already done, STRC. Design is open
     * and the engineer has filed a pending case-change request (edit). This
     * exercises the approval flow and the "reason visible to admin/PM" UI.
     */
    private function seedNileWithCaseRequest(Project $project, $tsrs, $pm, $eman, $khaled, $omar): void
    {
        $workflow = $this->makeWorkflow($project, 'sequential');

        $chain = [
            ['tsr' => 'PM Oversight',   'assignee' => $pm,     'status' => 'done',        'employee' => 'done'],
            ['tsr' => 'STRC. Design',   'assignee' => $eman,   'status' => 'in_progress', 'employee' => 'in_progress'],
            ['tsr' => 'MEP / Arch 2-3', 'assignee' => $eman,   'status' => 'locked',      'employee' => 'to_do'],
            ['tsr' => 'Facade F / N.V', 'assignee' => $khaled, 'status' => 'locked',      'employee' => 'to_do'],
            ['tsr' => 'Land SH.D',      'assignee' => $khaled, 'status' => 'locked',      'employee' => 'to_do'],
            ['tsr' => 'Cost Estimate',  'assignee' => $omar,   'status' => 'locked',      'employee' => 'to_do'],
        ];

        $tasks = [];
        foreach ($chain as $i => $row) {
            $tasks[$row['tsr']] = $this->makeTask($workflow->id, null, $tsrs->get($row['tsr']), $row, $i, '2026-05-04');
        }

        // Engineer flags a scope change on the in-progress task — admins/PMs
        // can see the reason inline and act on it from /approvals.
        TaskCaseRequest::create([
            'task_id'      => $tasks['STRC. Design']->id,
            'requested_by' => $eman->id,
            'from_case'    => 'Normal',
            'to_case'      => 'edit',
            'reason'       => 'Client revised the column grid after the kick-off review. Treating this as a scope edit, not a full redesign.',
            'status'       => 'pending',
        ]);
    }

    /**
     * Sahara — critical priority. Demonstrates the prerequisite DAG model:
     *   PM Oversight (root)
     *     └─▶ STRC. Design        ─┐
     *     └─▶ MEP / Arch 2-3 phase ┴─▶ Facade ─┐
     *                                          ├─▶ Cost Estimate
     *                                Land SH.D ┘   (waits for BOTH)
     * MEP/Arch phase has 4 parallel subtasks (MEP-2, MEP-3, Arch-2, Arch-3)
     * that split its hours equally. STRC. Design and the MEP phase both
     * unlock when PM Oversight is done — they run in parallel. Cost Estimate
     * has TWO upstream prereqs and only opens once both finish.
     */
    private function seedSaharaPhased(Project $project, $tsrs, $pm, $eman, $khaled, $layla, $omar): void
    {
        $workflow = $this->makeWorkflow($project, 'sequential');
        $base = '2026-05-10';

        $pmTask = $this->makeTask($workflow->id, null, $tsrs->get('PM Oversight'), [
            'assignee' => $pm, 'status' => 'done', 'employee' => 'done',
        ], 0, $base);

        $strc = $this->makeTask($workflow->id, null, $tsrs->get('STRC. Design'), [
            'assignee' => $eman, 'status' => 'open', 'employee' => 'in_progress',
        ], 1, $base);

        // Creating the main task auto-creates the 4 subtasks via the model
        // hook (MEP — Floor 2/3, Arch — Floor 2/3 are registered as subtask
        // TSRs under MEP / Arch 2-3). Then we patch each auto-created row
        // with its specific assignee and status.
        $mepPhase = $this->makeTask($workflow->id, null, $tsrs->get('MEP / Arch 2-3'), [
            'assignee' => $khaled, 'status' => 'in_progress', 'employee' => 'in_progress',
        ], 2, $base);

        $assignments = [
            'MEP — Floor 2'  => ['assignee' => $khaled, 'status' => 'open', 'employee' => 'in_progress'],
            'MEP — Floor 3'  => ['assignee' => $khaled, 'status' => 'open', 'employee' => 'to_do'],
            'Arch — Floor 2' => ['assignee' => $eman,   'status' => 'open', 'employee' => 'to_do'],
            'Arch — Floor 3' => ['assignee' => $eman,   'status' => 'open', 'employee' => 'to_do'],
        ];
        foreach ($mepPhase->subtasks()->get() as $i => $sub) {
            $a = $assignments[$sub->name] ?? null;
            if (! $a) continue;
            $sub->update([
                'assigned_to'     => $a['assignee']?->id,
                'assigned_date'   => date('Y-m-d', strtotime($base . " +{$i} days")),
                'status'          => $a['status'],
                'employee_status' => $a['employee'],
                'opened_at'       => now(),
                'started_at'      => $a['employee'] === 'in_progress' ? now() : null,
            ]);
        }

        $facade = $this->makeTask($workflow->id, null, $tsrs->get('Facade F / N.V'), [
            'assignee' => $layla, 'status' => 'locked', 'employee' => 'to_do',
        ], 3, $base);

        $land = $this->makeTask($workflow->id, null, $tsrs->get('Land SH.D'), [
            'assignee' => $khaled, 'status' => 'locked', 'employee' => 'to_do',
        ], 4, $base);

        $cost = $this->makeTask($workflow->id, null, $tsrs->get('Cost Estimate'), [
            'assignee' => $omar, 'status' => 'locked', 'employee' => 'to_do',
        ], 5, $base);

        // Wire the prereq edges. PM Oversight unlocks both Design tracks.
        // Facade waits for the MEP phase (and STRC). Land waits on STRC.
        // Cost Estimate waits for both Facade AND Land — it can't open
        // until they're both done.
        $strc->prerequisites()->sync([$pmTask->id]);
        $mepPhase->prerequisites()->sync([$pmTask->id]);
        $facade->prerequisites()->sync([$strc->id, $mepPhase->id]);
        $land->prerequisites()->sync([$strc->id]);
        $cost->prerequisites()->sync([$facade->id, $land->id]);
    }

    private function makeWorkflow(Project $project, string $mode = 'sequential'): Workflow
    {
        // $mode is accepted for call-site compatibility but ignored — gating
        // is per-task via prerequisites now, not a workflow-level setting.
        // The seeded chains (PM Oversight → STRC → MEP → Facade → Land →
        // Cost) match the VIP template tasks 1:1, so link the workflow back
        // to that template — otherwise WorkflowTemplate::workflows_count
        // reads 0 across the dashboard / templates page even though three
        // projects are clearly running it.
        $vipTemplateId = \App\Models\WorkflowTemplate::where('name', 'VIP')->value('id');

        return Workflow::updateOrCreate(
            ['project_id' => $project->id],
            [
                'name'        => $project->name . ' — Main Workflow',
                'template_id' => $vipTemplateId,
                'status'      => 'in_progress',
                'started_at'  => now(),
            ]
        );
    }

    private function makeTask(int $workflowId, ?int $parentId, ?Tsr $tsr, array $row, int $order, string $base): WorkflowTask
    {
        // $parentId is accepted for call-site compatibility but ignored —
        // root tasks no longer have a parent (subtasks live in their own
        // table now).
        $task = WorkflowTask::create([
            'workflow_id'     => $workflowId,
            'tsr_id'          => $tsr?->id,
            'name'            => $tsr?->name ?? 'Untitled task',
            'order'           => $order,
            'case'            => 'Normal',
            'assigned_to'     => $row['assignee']?->id,
            'assigned_date'   => date('Y-m-d', strtotime($base . " +{$order} days")),
            'status'          => $row['status'] ?? 'locked',
            'employee_status' => $row['employee'] ?? 'to_do',
            'opened_at'       => in_array($row['status'] ?? '', ['open', 'in_progress', 'done'], true) ? now() : null,
            'started_at'      => in_array($row['status'] ?? '', ['in_progress', 'done'], true) ? now() : null,
            'completed_at'    => ($row['status'] ?? '') === 'done' ? now() : null,
        ]);

        return $task;
    }
}
