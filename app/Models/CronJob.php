<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property array{goal: string, scope: array{in: list<string>, out: list<string>}|null, criteria: list<array<string, mixed>>}|null $work_item_template
 */
final class CronJob extends Model implements ProjectScoped
{
    protected $table = 'factory_cron_jobs';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'last_run_at' => 'datetime',
            'work_item_template' => 'array',
        ];
    }

    /** @return BelongsTo<FactoryInstance, $this> */
    public function factoryInstance(): BelongsTo
    {
        return $this->belongsTo(FactoryInstance::class, 'factory_id');
    }

    /** @return HasMany<CronRun, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(CronRun::class, 'cron_job_id');
    }

    public function owningProject(): Project
    {
        return $this->factoryInstance->project;
    }
}
