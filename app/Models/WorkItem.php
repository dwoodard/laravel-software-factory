<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use Database\Factories\WorkItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class WorkItem extends Model implements ProjectScoped
{
    /** @use HasFactory<WorkItemFactory> */
    use HasFactory;

    protected $table = 'factory_work_items';

    protected $guarded = ['id'];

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

    public function owningProject(): Project
    {
        return $this->factoryInstance->project;
    }
}
