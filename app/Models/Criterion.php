<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One acceptance criterion of a work item's spec. A check criterion passes when a named project check exits 0, an evidence
 * criterion when the run read or changed the named files, and a review criterion when a person or the reviewer says so.
 * Its status is written by the system or a person, never by an agent's own claim.
 */
final class Criterion extends Model implements ProjectScoped
{
    public const KINDS = ['check', 'review', 'evidence'];

    protected $table = 'factory_work_item_criteria';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'files' => 'array',
            'evaluated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<WorkItem, $this> */
    public function workItem(): BelongsTo
    {
        return $this->belongsTo(WorkItem::class, 'work_item_id');
    }

    public function owningProject(): Project
    {
        return $this->workItem->owningProject();
    }
}
