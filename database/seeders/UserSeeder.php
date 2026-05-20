<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        // `extra` = secondary roles. A PM who also does engineering work
        // gets the engineer secondary role so they appear in the TSR
        // eligibility picker and can be assigned tasks directly.
        $users = [
            ['name' => 'Amar', 'email' => 'Amar@skyd.om',    'role' => 'admin',              'extra' => []],
            ['name' => 'Sara PM',          'email' => 'Sara@skyd.om',       'role' => 'pm',                 'extra' => ['engineer']],
            ['name' => 'Eman Engineer',    'email' => 'Eman@skyd.om',     'role' => 'engineer',           'extra' => []],
            ['name' => 'Khaled Engineer',  'email' => 'Khaled@skyd.om',   'role' => 'engineer',           'extra' => []],
            ['name' => 'Layla Freelancer', 'email' => 'Layla@skyd.om',    'role' => 'freelancer',         'extra' => []],
            ['name' => 'Omar Finance',     'email' => 'Omar@skyd.om',  'role' => 'finance',            'extra' => []],
            ['name' => 'Yara BizDev',      'email' => 'Yara@skyd.om',   'role' => 'business developer', 'extra' => []],
        ];

        foreach ($users as $u) {
            $user = User::updateOrCreate(
                ['email' => $u['email']],
                [
                    'name'     => $u['name'],
                    'role'     => $u['role'],
                    'password' => Hash::make('password'),
                ]
            );

            // Replace secondary roles to match the seed exactly.
            $user->secondaryRoles()->delete();
            foreach ($u['extra'] as $r) {
                $user->secondaryRoles()->create(['role' => $r]);
            }
        }
    }
}
