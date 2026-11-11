<?php

namespace Database\Factories;

use App\Models\ApprovalRequest;
use App\Models\StepRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ApprovalRequest>
 */
class ApprovalRequestFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'step_run_id' => StepRun::factory(),
            'status' => 'pending',
            'requested_action' => ['action' => fake()->randomElement(config('factory.require_approval_for'))],
        ];
    }
}
