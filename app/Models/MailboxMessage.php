<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A message one factory sent another. It started a conversation with the receiving factory's lead, where the answer is.
 *
 * @property Carbon|null $created_at
 */
final class MailboxMessage extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'factory_mailbox';

    protected $guarded = ['id'];

    /** @return BelongsTo<FactoryInstance, $this> */
    public function from(): BelongsTo
    {
        return $this->belongsTo(FactoryInstance::class, 'from_factory_id');
    }

    /** @return BelongsTo<FactoryInstance, $this> */
    public function to(): BelongsTo
    {
        return $this->belongsTo(FactoryInstance::class, 'to_factory_id');
    }
}
