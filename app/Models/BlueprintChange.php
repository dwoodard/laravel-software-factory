<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One entry in a blueprint's append-only change log: a version made, changed, activated or retired, with why and who.
 *
 * @property array<string, mixed>|null $before
 * @property array<string, mixed>|null $after
 * @property Carbon|null $created_at
 */
final class BlueprintChange extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'factory_blueprint_changes';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        self::updating(fn () => throw new LogicException('The blueprint change log is append-only.'));
        self::deleting(fn () => throw new LogicException('The blueprint change log is append-only.'));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array', 'version' => 'integer'];
    }
}
