<?php

namespace Database\Factories;

use App\Models\FactoryInstance;
use App\Models\WorkItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WorkItem>
 */
class WorkItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'factory_id' => FactoryInstance::factory(),
            'title' => fake()->randomElement(['Review the checkout changes', 'Fix the flaky payment test', 'Write release notes for 2.4', 'Triage last week\'s bug reports', 'Check error rates since the last deploy', 'Document the new settings page']),
            'description' => fake()->randomElement(['Look at what changed and report anything risky.', 'Find the cause and propose the smallest fix.', 'Summarize the finished work for users.', null]),
            'status' => 'pending',
        ];
    }
}
