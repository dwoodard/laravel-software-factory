<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A run's change, packaged as one commit's patch for a person to accept or reject.
 *
 * @property Carbon|null $decided_at
 * @property Carbon|null $review_opened_at
 * @property list<array<string, mixed>>|null $criteria_summary
 * @property list<array{path: string, insertions: int, deletions: int}>|null $files
 */
final class ChangeSet extends Model implements ProjectScoped
{
    public const STATUSES = ['pending_review', 'accepted', 'rejected', 'superseded'];

    protected $table = 'factory_change_sets';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'files' => 'array',
            'criteria_summary' => 'array',
            'too_large' => 'boolean',
            'decided_at' => 'datetime',
            'review_opened_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<FactoryInstance, $this> */
    public function factoryInstance(): BelongsTo
    {
        return $this->belongsTo(FactoryInstance::class, 'factory_id');
    }

    /** @return BelongsTo<WorkItem, $this> */
    public function workItem(): BelongsTo
    {
        return $this->belongsTo(WorkItem::class, 'work_item_id');
    }

    /** @return BelongsTo<WorkflowRun, $this> */
    public function workflowRun(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class, 'workflow_run_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    public function owningProject(): Project
    {
        return $this->factoryInstance->project;
    }
}
