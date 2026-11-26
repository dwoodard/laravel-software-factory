<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use Database\Factories\WorkflowRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 */
final class WorkflowRun extends Model implements ProjectScoped
{
    /** @use HasFactory<WorkflowRunFactory> */
    use HasFactory;

    protected $table = 'factory_workflow_runs';

    protected $guarded = ['id'];

    /** @return BelongsTo<WorkItem, $this> */
    public function workItem(): BelongsTo
    {
        return $this->belongsTo(WorkItem::class);
    }

    /** @return BelongsTo<Agent, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    /** @return HasMany<StepRun, $this> */
    public function steps(): HasMany
    {
        return $this->hasMany(StepRun::class, 'workflow_run_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'definition' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function owningProject(): Project
    {
        return $this->workItem->factoryInstance->project;
    }

    /** @return HasOne<ChangeSet, $this> */
    public function changeSet(): HasOne
    {
        return $this->hasOne(ChangeSet::class, 'workflow_run_id');
    }
}
