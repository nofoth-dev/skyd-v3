<?php

namespace Database\Seeders;

use App\Models\Tsr;
use App\Models\WorkflowTemplate;
use App\Models\WorkflowTemplateTask;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class WorkflowTemplateSeeder extends Seeder
{
    /**
     * The firm's single villa workflow template — "Gold" (rebuilt 2026-06-07
     * to match production; the old Golden / Diamond / VIP tiers were dropped).
     *
     * Only the top-level (phase) tasks are listed here. Subtasks come from the
     * TSR catalog automatically: the "Arch", "Facade", "Stuct" and "ARCH Subm"
     * rows point at container TSRs, and WorkflowTask::created materialises their
     * subtask TSRs when the template is applied to a project.
     *
     * The DAG below is the prerequisite graph cloned into each project's
     * workflow on apply — it gates which phase opens next.
     */
    public function run(): void
    {
        $tsr = Tsr::all()->keyBy('name');

        $template = WorkflowTemplate::updateOrCreate(
            ['name' => 'Gold'],
            [
                'description' => 'Standard villa flow: sales → architecture concept → facade → structure → MEP → municipality submission → architectural submission.',
                'is_active'   => true,
            ]
        );

        // Rebuild from scratch. Mass delete (no model events) — the FK
        // cascadeOnDelete clears this template's DAG edges with it.
        $template->tasks()->delete();

        // Ordered phase list (top-level tasks only).
        $taskNames = [
            'Sales Meeting',
            'Arch',
            'ARCH ARCHIVING',
            'Retargeting(Package Upgrade)',
            'Facade',
            '2nd Payment',
            'BIM',
            'BIM CHECK',
            'Stuct',
            'Non-approved Delivery',
            'Munisiplity Submission',
            'Basic MEP',
            'Nama Submission',
            '3ird Payment',
            'ARCH Subm',
        ];

        // task name => prerequisite task names (the template DAG).
        $dependencies = [
            'Arch'                         => ['Sales Meeting'],
            'ARCH ARCHIVING'               => ['Arch'],
            'Retargeting(Package Upgrade)' => ['Arch'],
            'Facade'                       => ['Retargeting(Package Upgrade)'],
            '2nd Payment'                  => ['Facade'],
            'BIM'                          => ['2nd Payment'],
            'BIM CHECK'                    => ['BIM'],
            'Stuct'                        => ['BIM CHECK'],
            'Non-approved Delivery'        => ['Stuct'],
            'Munisiplity Submission'       => ['Stuct'],
            'Basic MEP'                    => ['Stuct'],
            'Nama Submission'              => ['Munisiplity Submission', 'Basic MEP'],
            '3ird Payment'                 => ['Nama Submission'],
            'ARCH Subm'                    => ['3ird Payment'],
        ];

        $taskByName = [];
        foreach ($taskNames as $i => $name) {
            $t_tsr = $tsr->get($name);
            if (! $t_tsr) {
                $this->command?->warn("TsrSeeder did not produce TSR '{$name}' — skipped in Gold template.");
                continue;
            }

            $taskByName[$name] = WorkflowTemplateTask::create([
                'template_id' => $template->id,
                'tsr_id'      => $t_tsr->id,
                'name'        => $name,
                'order'       => $i,
            ]);
        }

        // Wire the prerequisite DAG.
        foreach ($dependencies as $name => $prereqNames) {
            $task = $taskByName[$name] ?? null;
            if (! $task) {
                continue;
            }

            $prereqIds = collect($prereqNames)
                ->map(fn ($n) => $taskByName[$n]?->id)
                ->filter()
                ->all();

            if ($prereqIds) {
                $task->prerequisites()->sync($prereqIds);
            }
        }
    }
}
