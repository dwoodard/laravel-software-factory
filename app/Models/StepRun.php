<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use Database\Factories\StepRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class StepRun extends Model implements ProjectScoped
{
    /** @use HasFactory<StepRunFactory> */
    use HasFactory;

    protected $table = 'factory_step_runs';

    protected $guarded = ['id'];

    /** @return HasMany<ApprovalRequest, $this> */
    public function approvalRequests(): HasMany
    {
        return $this->hasMany(ApprovalRequest::class, 'step_run_id');
    }

    /** @return HasMany<ToolCall, $this> */
    public function toolCalls(): HasMany
    {
        return $this->hasMany(ToolCall::class, 'step_run_id');
    }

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

    public function owningProject(): Project
    {
        return $this->workflowRun->owningProject();
    }
}
