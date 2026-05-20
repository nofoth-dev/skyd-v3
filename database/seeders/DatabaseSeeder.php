<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            UserSeeder::class,
            TsrSeeder::class,
            WorkflowTemplateSeeder::class,
            ClientSeeder::class,
            ProjectSeeder::class,
            WorkflowSeeder::class,
        ]);
    }
}
