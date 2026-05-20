<?php

namespace Database\Seeders;

use App\Models\client;
use App\Models\Project;
use Illuminate\Database\Seeder;

class ProjectSeeder extends Seeder
{
    public function run(): void
    {
        $clients = client::all()->keyBy('name');

        // Each of the three projects targets a different priority tier so the
        // factor multipliers (1.00 / 0.80 / 0.65) and the workflow patterns
        // (flat vs. phased) are all visible after seeding.
        $projects = [
            [
                'client'     => 'Acme Holdings',
                'name'       => 'Acme HQ — Tower A',
                'sign_date'  => '2026-04-10',
                'start_date' => '2026-05-01',
                'lod'        => '400',
                'area'       => 400,
                'priority'   => 'standard',
                'status'     => 'in_progress',
            ],
            [
                'client'     => 'Nile Developers',
                'name'       => 'Nile Heights — Phase 1',
                'sign_date'  => '2026-03-22',
                'start_date' => '2026-05-04',
                'lod'        => '300',
                'area'       => 600,
                'priority'   => 'priority',
                'status'     => 'in_progress',
            ],
            [
                'client'     => 'Sahara Estates',
                'name'       => 'Sahara Villas',
                'sign_date'  => '2026-04-28',
                'start_date' => '2026-05-10',
                'lod'        => '400',
                'area'       => 800,
                'priority'   => 'critical',
                'status'     => 'in_progress',
            ],
            // area = -1 is the "area doesn't apply" sentinel — used for
            // consultancy / advisory projects with no buildable square-meter
            // figure. FactorCalculator::kpiPoint short-circuits past both the
            // area adjustment AND the case factor in this branch (KPI =
            // baseline × scale, nothing else), so the KPI column shows the
            // raw baseline points.
            [
                'client'     => 'Acme Holdings',
                'name'       => 'Acme Advisory Retainer',
                'sign_date'  => '2026-05-05',
                'start_date' => '2026-05-15',
                'lod'        => '300',
                'area'       => -1,
                'priority'   => 'standard',
                'status'     => 'in_progress',
            ],
        ];

        foreach ($projects as $p) {
            $client = $clients[$p['client']] ?? null;
            if (! $client) continue;

            Project::updateOrCreate(
                ['name' => $p['name'], 'client_id' => $client->id],
                [
                    'sign_date'  => $p['sign_date'],
                    'start_date' => $p['start_date'],
                    'lod'        => $p['lod'],
                    'area'       => $p['area'],
                    'priority'   => $p['priority'],
                    'status'     => $p['status'],
                ]
            );
        }
    }
}
