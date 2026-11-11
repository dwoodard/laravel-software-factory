<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class WorkItem extends Model
{
    protected $table = 'tsf_work_items';

    protected $guarded = ['id'];

    public function factory(): BelongsTo { return $this->belongsTo(FactoryInstance::class, 'factory_id'); }
    public function runs(): HasMany { return $this->hasMany(WorkflowRun::class, 'work_item_id'); }
}
