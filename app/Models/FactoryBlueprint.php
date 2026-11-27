<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One version of a blueprint: the template a factory starts from, as data. Its body says the team: the mission, the
 * runtime and model, the lead's extra tools and duty, and each member with its lane, prompt, tools and duty.
 *
 * @property array<string, mixed> $body
 */
final class FactoryBlueprint extends Model
{
    public const STATUSES = ['draft', 'active', 'retired'];

    protected $table = 'factory_blueprints';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['body' => 'array', 'version' => 'integer', 'cloned_from_version' => 'integer'];
    }

    public function ref(): string
    {
        return "{$this->key} v{$this->version}";
    }
}
