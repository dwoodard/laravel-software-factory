<?php

namespace Database\Seeders;

use App\Models\ApprovalRequest;
use App\Models\StepRun;
use Illuminate\Database\Seeder;

class ApprovalRequestSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        StepRun::query()->limit(2)->get()->each(fn (StepRun $s) => ApprovalRequest::factory()->for($s, 'stepRun')->create());
    }
}
