<?php

namespace Database\Seeders;

use App\Models\Tsr;
use App\Models\User;
use Illuminate\Database\Seeder;

class TsrSeeder extends Seeder
{
    public function run(): void
    {
        // Main TSRs: time-bearing task types used as top-level phases.
        //   expect_hours = hours we promise the client (always >= actual).
        //   actual_hours = real internal time the task typically takes.
        // Subtask TSRs: pure labels for subtasks under a phase. They carry no
        // hours of their own — workflow hours come from slicing the parent.
        $catalog = [
            ['name' => 'MEP / Arch 2-3', 'method' => 'waterfall', 'kind' => 'main',    'expect_hours' => 40,  'actual_hours' => 14, 'eligible' => ['eman@skyd.local', 'khaled@skyd.local']],
            ['name' => 'Facade F / N.V', 'method' => 'waterfall', 'kind' => 'main',    'expect_hours' => 24,  'actual_hours' => 9,  'eligible' => ['khaled@skyd.local', 'layla@skyd.local']],
            ['name' => 'Land SH.D',      'method' => 'agile',     'kind' => 'main',    'expect_hours' => 16,  'actual_hours' => 5,  'eligible' => ['khaled@skyd.local', 'eman@skyd.local']],
            ['name' => 'STRC. Design',   'method' => 'waterfall', 'kind' => 'main',    'expect_hours' => 120, 'actual_hours' => 15, 'eligible' => ['eman@skyd.local']],
            ['name' => 'PM Oversight',   'method' => 'Resp',      'kind' => 'main',    'expect_hours' => 8,   'actual_hours' => 2,  'eligible' => ['pm@skyd.local', 'admin@skyd.local']],
            ['name' => 'Cost Estimate',  'method' => 'Finance',   'kind' => 'main',    'expect_hours' => 12,  'actual_hours' => 4,  'eligible' => ['finance@skyd.local']],

            // Subtask TSRs — labels under a parent main TSR. Method inherits
            // from the parent at apply time, so it's null here.
            ['name' => 'MEP — Floor 2',  'method' => null, 'kind' => 'subtask', 'parent' => 'MEP / Arch 2-3', 'expect_hours' => 0, 'actual_hours' => null, 'eligible' => ['eman@skyd.local', 'khaled@skyd.local']],
            ['name' => 'MEP — Floor 3',  'method' => null, 'kind' => 'subtask', 'parent' => 'MEP / Arch 2-3', 'expect_hours' => 0, 'actual_hours' => null, 'eligible' => ['eman@skyd.local', 'khaled@skyd.local']],
            ['name' => 'Arch — Floor 2', 'method' => null, 'kind' => 'subtask', 'parent' => 'MEP / Arch 2-3', 'expect_hours' => 0, 'actual_hours' => null, 'eligible' => ['eman@skyd.local']],
            ['name' => 'Arch — Floor 3', 'method' => null, 'kind' => 'subtask', 'parent' => 'MEP / Arch 2-3', 'expect_hours' => 0, 'actual_hours' => null, 'eligible' => ['eman@skyd.local']],
        ];

        $users = User::all()->keyBy('email');

        // Iterate in catalog order so main TSRs exist before subtasks try to
        // resolve their parent_tsr_id link.
        foreach ($catalog as $row) {
            $eligibleEmails = $row['eligible'];
            $parentName     = $row['parent'] ?? null;
            unset($row['eligible'], $row['parent']);

            $row['parent_tsr_id'] = $parentName
                ? Tsr::where('name', $parentName)->value('id')
                : null;

            $tsr = Tsr::updateOrCreate(
                ['name' => $row['name']],
                $row + ['case' => 'Normal', 'factor' => 1.00]
            );

            $eligibleIds = collect($eligibleEmails)
                ->map(fn ($email) => $users->get($email)?->id)
                ->filter()
                ->values()
                ->all();

            $tsr->eligibleUsers()->sync($eligibleIds);
        }
    }
}
