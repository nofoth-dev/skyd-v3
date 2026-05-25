<?php

namespace Database\Seeders;

use App\Models\Tsr;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TsrSeeder extends Seeder
{
    /**
     * Real catalog from Eman's master sheet (provided 2026-05-25).
     *
     * Columns: name | method | expect_hours (client-promised) | actual_hours.
     * Method values in the source sheet ("Resp.", "Waterfull", "Agile",
     * "Ops.", "Finance", "Complain") are normalised to the tsrs.method enum.
     * Blank methods stay null; blank hours stay 0 / null.
     *
     * Two rows in the source share the name "SH.D (6)" — the second is the
     * additional-iteration phase before "Add SH.D (1)", so it's renamed
     * "SH.D (6) — Additional" to keep updateOrCreate's name-key unique.
     */
    public function run(): void
    {
        DB::table('tsr_user')->delete();
        Tsr::query()->delete();

        foreach ($this->catalog() as $row) {
            Tsr::create([
                'name'         => $row[0],
                'method'       => $row[1],
                'expect_hours' => $row[2] ?? 0,
                'actual_hours' => $row[3] ?? null,
                'kind'         => 'main',
                'case'         => 'Normal',
                'factor'       => 1.00,
            ]);
        }
    }

    /**
     * [name, method, expect_hours, actual_hours].
     * expect_hours = 0 and actual_hours = null where the sheet was blank.
     */
    private function catalog(): array
    {
        return [
            ['Archiving - M',                          'Resp',          4,   4],
            ['Ops Management - M',                     'Resp',          24,  24],
            ['Arch & Civil Coordinator - M',           'Resp',          32,  32],
            ['Arch & Civil Comunicator - M',           'Resp',          60,  60],
            ['Int. Coordinator - M',                   'Resp',          16,  16],
            ['Int. Comunicator - M',                   'Resp',          24,  24],
            ['Interior Freelancer Leading - M',        'Resp',          24,  24],
            ['Structure Freelancer Leading - M',       'Resp',          24,  24],
            ['Office Printed paper - M',               'Resp',          8,   8],
            ['Contractor / Supplier meeting - M',      'Resp',          4,   4],
            ['Leaves and Evaluation - M',              'Resp',          23,  23],
            ['Business Development - Q',               'Resp',          24,  24],

            ['Client Contract Prepartion',             'waterfall',     8,   1],
            ['Client Meeting',                         'waterfall',     2,   2],
            ['Visit, Arch Meeting follow up',          'waterfall',     1,   1],
            ['Moodboard, Int, Meeting follow up',      'waterfall',     1,   1],

            ['Architecture concept',                   'agile',         120, 4],
            ['Architecture Finalizing',                'agile',         120, 4],
            ['Facade / F / N.V',                       'agile',         120, 20],
            ['Addintional Side',                       'agile',         120, 4],

            ['ARCH ARCHIVING',                         null,            0,   null],

            ['BIM',                                    'waterfall',     40,  24],
            ['BIM CHECK',                              'waterfall',     16,  2],
            ['STRC. Design Coo.',                      'agile',         80,  8],
            ['Stuct. CHECK',                           'agile',         16,  4],
            ['Munisiplity Submission',                 'agile',         16,  4],
            ['Electric Coo.',                          'waterfall',     8,   6],
            ['Basic MEP',                              'waterfall',     56,  2],
            ['MEP (Arch 2-3)',                         'waterfall',     40,  24],
            ['ARCH submission',                        'waterfall',     40,  8],
            ['ARCH Printing',                          'waterfall',     8,   2],
            ['Arch Vid',                               'waterfall',     24,  4],
            ['Plans + MEP (Int.)',                     'waterfall',     120, 28],

            ['Hall',                                   'agile',         120, 16],
            ['Majlis',                                 'agile',         120, 16],
            ['Master',                                 'agile',         120, 16],
            ['Dressing',                               'agile',         120, 8],
            ['Wash',                                   'agile',         120, 4],
            ['Master Bathroom',                        'agile',         120, 12],
            ['SH.D (6)',                               'waterfall',     120, 40],
            ['Room',                                   'agile',         120, 16],
            ['Dining',                                 'agile',         120, 16],
            ['Kitchen',                                'agile',         120, 16],
            ['Bathroom',                               'agile',         120, 8],
            ['Loundry',                                'agile',         120, 8],
            ['Lobby',                                  'agile',         120, 8],

            ['MEP - M.Bath Modificatin',               'waterfall',     40,  1],
            ['Combine Photo',                          'waterfall',     8,   1],
            ['SH.D (6) — Additional',                  'waterfall',     64,  32],
            ['Add SH.D (1)',                           'waterfall',     64,  16],
            ['Int. Printing',                          'waterfall',     8,   2],
            ['Vid - Interior',                         'waterfall',     24,  4],

            ['Landscape',                              'agile',         120, 40],
            ['Land SH.D',                              'waterfall',     160, 24],
            ['Commercial Design',                      'agile',         56,  40],
            ['Commercial SH.D (Including W,S&P)',      'waterfall',     40,  32],

            ['Unique Task',                            'ops',           40,  1],
            ['Prob. Sloving',                          'Complain',      8,   2],

            ['2nd Payment Follwup',                    null,            0,   null],
            ['3ird Payment Follwup',                   null,            0,   null],
            ['Last Payment Follwup',                   null,            0,   null],
            ['Retargeting (Package Upgrade)',          null,            0,   null],

            // Method "leave" so FactorCalculator::kpiPoint zeroes it out and
            // the row shows up on the sheet without scoring KPI.
            ['Leave',                                  'leave',         8,   8],

            ['Workshop - Q',                           'Resp',          176, 12],
            ['Knowledge Sharing',                      'Resp',          176, 8],
            ['Training - Q',                           'Resp',          176, 24],
            ['Meeting Room Screen - Q',                'Resp',          176, 16],
            ['Competitor Feasibility Study - Q',       'Resp',          176, 8],
            ['Development Meeting - Q',                'Resp',          176, 4],
            ['Programming & System Update - Q',        'Resp',          176, 8],

            ['Won Contract - 100',                     'Finance',       0,   null],
            ['Won Contract - 66',                      'Finance',       0,   null],
            ['Won Contract - 33',                      'Finance',       0,   null],
            ['Accepted Tender Suggestion',             'Finance',       0,   null],
            ['Won Tender',                             'Finance',       0,   null],
            ['Upgrade Contract',                       'Finance',       0,   null],
        ];
    }
}
