<?php

namespace App\Models;

use Database\Factories\StepRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class StepRun extends Model
{
    /** @use HasFactory<StepRunFactory> */
    use HasFactory;

    protected $table = 'tsf_step_runs';

    protected $guarded = ['id'];

    /** @return BelongsTo<WorkflowRun, $this> */
    public function workflowRun(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'input' => 'array',
            'output' => 'array',
        ];
    }
}
