<?php

namespace Database\Factories;

use App\Models\ToolDefinition;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ToolDefinition>
 */
class ToolDefinitionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->slug(2),
            'version' => '1.0.0',
            'contract' => [],
            'approved' => false,
        ];
    }
}
