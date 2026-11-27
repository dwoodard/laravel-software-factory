<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One change to how a factory works, in its append-only change log.
 *
 * @property array<string, mixed>|null $before
 * @property array<string, mixed>|null $after
 * @property Carbon|null $created_at
 */
final class FactoryChange extends Model implements ProjectScoped
{
    public const KINDS = ['prompt', 'tools', 'model', 'duty', 'checks', 'budget', 'blueprint_upgrade', 'mission', 'stage'];

    public const UPDATED_AT = null;

    protected $table = 'factory_changes';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        // The log is a record: a row is never changed or removed. A factory's rows go when the factory does (purge).
        self::updating(fn () => throw new LogicException('The change log is append-only.'));
        self::deleting(fn () => throw new LogicException('The change log is append-only.'));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array'];
    }

    /** @return BelongsTo<FactoryInstance, $this> */
    public function factoryInstance(): BelongsTo
    {
        return $this->belongsTo(FactoryInstance::class, 'factory_id');
    }

    public function owningProject(): Project
    {
        return $this->factoryInstance->project;
    }
}
