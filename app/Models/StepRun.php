<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class StepRun extends Model
{
    protected $table = 'tsf_step_runs';

    protected $guarded = ['id'];

    public function workflowRun(): BelongsTo { return $this->belongsTo(WorkflowRun::class); }
}
