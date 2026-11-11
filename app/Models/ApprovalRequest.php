<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class ApprovalRequest extends Model
{
    protected $table = 'tsf_approval_requests';

    protected $guarded = ['id'];

    public function stepRun(): BelongsTo { return $this->belongsTo(StepRun::class); }
}
