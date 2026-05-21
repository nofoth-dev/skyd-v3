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
        // Email keys must match UserSeeder. Engineer roster after the
        // 2026-05-20 rename: eman, khadija, mahmoud, sirine, rayan, plus
        // Nawar (PM with engineer secondary), Layla (freelancer), and
        // Abd al haleem (finance) / Amar (admin) for the non-engineering
        // TSRs. PM Oversight + Client Briefing stay PM-only; Cost Estimate
        // stays finance-only — adding engineers to those would muddle the
        // type intent. Engineers are added broadly to the technical TSRs
        // so the eligibility picker reflects the full available roster.
        $engineers = ['eman@skyd.om', 'khadija@skyd.om', 'mahmoud@skyd.om', 'sirine@skyd.om', 'rayan@skyd.om'];

        $catalog = [
            ['name' => 'MEP / Arch 2-3', 'method' => 'waterfall',      'kind' => 'main',    'expect_hours' => 40,  'actual_hours' => 14, 'eligible' => $engineers],
            ['name' => 'Facade F / N.V', 'method' => 'waterfall',      'kind' => 'main',    'expect_hours' => 24,  'actual_hours' => 9,  'eligible' => [...$engineers, 'layla@skyd.om']],
            ['name' => 'Land SH.D',      'method' => 'agile',          'kind' => 'main',    'expect_hours' => 16,  'actual_hours' => 5,  'eligible' => $engineers],
            ['name' => 'STRC. Design',   'method' => 'waterfall',      'kind' => 'main',    'expect_hours' => 120, 'actual_hours' => 15, 'eligible' => $engineers],
            ['name' => 'PM Oversight',   'method' => 'Resp',           'kind' => 'main',    'expect_hours' => 8,   'actual_hours' => 2,  'eligible' => ['nawar@skyd.om', 'amar@skyd.om']],
            ['name' => 'Cost Estimate',  'method' => 'Finance',        'kind' => 'main',    'expect_hours' => 12,  'actual_hours' => 4,  'eligible' => ['abd.al.haleem@skyd.om']],

            // method=leave: paid leave / off-day. FactorCalculator::kpiPoint
            // returns null for these (the row shows up on the sheet but
            // scores zero KPI). expect_hours stays 0 so K doesn't bill the
            // client either. Every engineer + freelancer can log leave.
            ['name' => 'Paid Leave',     'method' => 'leave',          'kind' => 'main',    'expect_hours' => 0,   'actual_hours' => null, 'eligible' => [...$engineers, 'layla@skyd.om']],

            // method=Client Meeting: scheduled discussion with the client.
            // TaskScheduler::delayToTaskRatio drops these from column T —
            // a meeting "delay" isn't measurable engineering work.
            ['name' => 'Client Briefing','method' => 'Client Meeting', 'kind' => 'main',    'expect_hours' => 4,   'actual_hours' => 2,    'eligible' => ['nawar@skyd.om', 'amar@skyd.om']],

            // Subtask TSRs — labels under a parent main TSR. Method inherits
            // from the parent at apply time, so it's null here.
            ['name' => 'MEP — Floor 2',  'method' => null, 'kind' => 'subtask', 'parent' => 'MEP / Arch 2-3', 'expect_hours' => 0, 'actual_hours' => null, 'eligible' => $engineers],
            ['name' => 'MEP — Floor 3',  'method' => null, 'kind' => 'subtask', 'parent' => 'MEP / Arch 2-3', 'expect_hours' => 0, 'actual_hours' => null, 'eligible' => $engineers],
            ['name' => 'Arch — Floor 2', 'method' => null, 'kind' => 'subtask', 'parent' => 'MEP / Arch 2-3', 'expect_hours' => 0, 'actual_hours' => null, 'eligible' => $engineers],
            ['name' => 'Arch — Floor 3', 'method' => null, 'kind' => 'subtask', 'parent' => 'MEP / Arch 2-3', 'expect_hours' => 0, 'actual_hours' => null, 'eligible' => $engineers],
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
