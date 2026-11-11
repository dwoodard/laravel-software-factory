<?php

namespace Database\Factories;

use App\Models\FactoryInstance;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<FactoryInstance>
 */
class FactoryInstanceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'name' => $name = fake()->unique()->company(),
            'slug' => Str::slug($name),
            'mission' => fake()->sentence(),
            'lifecycle' => 'persistent',
            'status' => 'active',
            'settings' => [],
        ];
    }
}
