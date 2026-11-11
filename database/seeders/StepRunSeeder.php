<?php

namespace Database\Seeders;

use App\Models\StepRun;
use App\Models\WorkflowRun;
use Illuminate\Database\Seeder;

class StepRunSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        WorkflowRun::query()->each(fn (WorkflowRun $r) => StepRun::factory()->count(2)->state(['status' => 'completed'])->for($r, 'workflowRun')->create());
    }
}
