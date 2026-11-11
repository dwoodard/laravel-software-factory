<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class WorkflowRun extends Model
{
    protected $table = 'tsf_workflow_runs';

    protected $guarded = ['id'];

    public function workItem(): BelongsTo { return $this->belongsTo(WorkItem::class); }
    public function steps(): HasMany { return $this->hasMany(StepRun::class, 'workflow_run_id'); }
}
