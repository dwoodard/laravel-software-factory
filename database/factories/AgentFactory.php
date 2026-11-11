<?php

namespace Database\Factories;

use App\Models\Agent;
use App\Models\FactoryInstance;
use App\Support\AgentPresets;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Agent>
 */
class AgentFactory extends Factory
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
            'name' => fake()->firstName(),
            'runtime' => 'laravel-ai',
            'provider' => null,
            'model' => null,
            'instructions' => AgentPresets::general(),
            'settings' => [],
        ];
    }
}
