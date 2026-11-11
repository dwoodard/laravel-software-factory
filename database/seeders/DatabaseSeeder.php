<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            AdminUserSeeder::class,
            ProjectSeeder::class,
            FactoryInstanceSeeder::class,
            AgentSeeder::class,
            WorkItemSeeder::class,
            WorkflowRunSeeder::class,
            StepRunSeeder::class,
            ApprovalRequestSeeder::class,
            ToolDefinitionSeeder::class,
        ]);
    }
}
