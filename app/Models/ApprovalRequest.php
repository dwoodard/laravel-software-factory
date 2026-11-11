<?php

namespace App\Models;

use Database\Factories\ApprovalRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ApprovalRequest extends Model
{
    /** @use HasFactory<ApprovalRequestFactory> */
    use HasFactory;

    protected $table = 'lsf_approval_requests';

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
        ];
    }
}
