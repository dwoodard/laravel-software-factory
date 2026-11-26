<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use Database\Factories\WorkItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property array{in: list<string>, out: list<string>}|null $scope
 * @property Carbon|null $spec_drafted_at
 * @property Carbon|null $spec_opened_at
 * @property Carbon|null $spec_approved_at
 * @property Carbon|null $spec_sent_back_at
 * @property Carbon|null $outcome_at
 */
final class WorkItem extends Model implements ProjectScoped
{
    /** @use HasFactory<WorkItemFactory> */
    use HasFactory;

    protected $table = 'factory_work_items';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'scope' => 'array',
            'outcome_at' => 'datetime',
            'spec_edited' => 'boolean',
            'spec_drafted_at' => 'datetime',
            'spec_opened_at' => 'datetime',
            'spec_approved_at' => 'datetime',
            'spec_sent_back_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<FactoryInstance, $this> */
    public function factoryInstance(): BelongsTo
    {
        return $this->belongsTo(FactoryInstance::class, 'factory_id');
    }

    /** @return HasMany<WorkflowRun, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(WorkflowRun::class, 'work_item_id');
    }

    /** @return HasMany<SpecFeedback, $this> */
    public function specFeedback(): HasMany
    {
        return $this->hasMany(SpecFeedback::class, 'work_item_id');
    }

    /** @return HasMany<Criterion, $this> */
    public function criteria(): HasMany
    {
        return $this->hasMany(Criterion::class, 'work_item_id')->orderBy('position');
    }

    /** @return HasMany<ChangeSet, $this> */
    public function changeSets(): HasMany
    {
        return $this->hasMany(ChangeSet::class, 'work_item_id');
    }

    /** @return BelongsTo<User, $this> */
    public function specApprovedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'spec_approved_by_user_id');
    }

    public function owningProject(): Project
    {
        return $this->factoryInstance->project;
    }
}
