<?php

namespace Database\Seeders;

use App\Models\WorkflowRun;
use App\Models\WorkItem;
use Illuminate\Database\Seeder;

class WorkflowRunSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        WorkItem::query()->each(fn (WorkItem $w) => WorkflowRun::factory()->for($w, 'workItem')->create());
    }
}
