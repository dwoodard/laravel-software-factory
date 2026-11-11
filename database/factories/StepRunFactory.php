<?php

namespace Database\Factories;

use App\Enums\StepType;
use App\Models\StepRun;
use App\Models\WorkflowRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StepRun>
 */
class StepRunFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workflow_run_id' => WorkflowRun::factory(),
            'step_key' => fake()->unique()->slug(2),
            'type' => fake()->randomElement(array_column(StepType::cases(), 'value')),
            'status' => 'pending',
            'attempts' => 0,
        ];
    }
}
