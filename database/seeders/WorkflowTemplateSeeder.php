<?php

namespace Database\Seeders;

use App\Models\Tsr;
use App\Models\WorkflowTemplate;
use App\Models\WorkflowTemplateTask;
use Illuminate\Database\Seeder;

class WorkflowTemplateSeeder extends Seeder
{
    public function run(): void
    {
        $tsr = Tsr::all()->keyBy('name');

        $templates = [
            [
                'name'        => 'VIP',
                'description' => 'White-glove service. Full engineering coverage with PM oversight and final cost estimate.',
                'tasks'       => [
                    'PM Oversight', 'STRC. Design', 'MEP / Arch 2-3',
                    'Facade F / N.V', 'Land SH.D', 'Cost Estimate',
                ],
            ],
            [
                'name'        => 'Diamond',
                'description' => 'Premium engineering. All five core disciplines plus cost estimate.',
                'tasks'       => [
                    'STRC. Design', 'MEP / Arch 2-3', 'Facade F / N.V',
                    'Land SH.D', 'Cost Estimate',
                ],
            ],
            [
                'name'        => 'Golden',
                'description' => 'Core fast-track. Structure and MEP/Architecture only.',
                'tasks'       => ['STRC. Design', 'MEP / Arch 2-3'],
            ],
        ];

        foreach ($templates as $t) {
            $template = WorkflowTemplate::updateOrCreate(
                ['name' => $t['name']],
                [
                    'description' => $t['description'],
                    'is_active'   => true,
                ]
            );

            $template->tasks()->delete();

            foreach ($t['tasks'] as $i => $tsrName) {
                $t_tsr = $tsr->get($tsrName);
                if (! $t_tsr) continue;

                WorkflowTemplateTask::create([
                    'template_id' => $template->id,
                    'tsr_id'      => $t_tsr->id,
                    'name'        => $tsrName,
                    'order'       => $i,
                ]);
            }
        }
    }
}
