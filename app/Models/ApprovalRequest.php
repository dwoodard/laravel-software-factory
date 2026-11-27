<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use Database\Factories\ApprovalRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $decided_at
 * @property array<string, mixed>|null $requested_action what the agent asked for, and what the operation listed for the person
 */
final class ApprovalRequest extends Model implements ProjectScoped
{
    /** @use HasFactory<ApprovalRequestFactory> */
    use HasFactory;

    protected $table = 'factory_approval_requests';

    protected $guarded = ['id'];

    /** @return BelongsTo<StepRun, $this> */
    public function stepRun(): BelongsTo
    {
        return $this->belongsTo(StepRun::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'requested_action' => 'array',
            'expires_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<FactoryInstance, $this> */
    public function factoryInstance(): BelongsTo
    {
        return $this->belongsTo(FactoryInstance::class, 'factory_id');
    }

    public function owningProject(): Project
    {
        return $this->factory_id ? $this->factoryInstance->project : $this->stepRun->owningProject();
    }
}
