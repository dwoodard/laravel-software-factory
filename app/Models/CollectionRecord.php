<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One record in a factory's collection, with who wrote it, who changed it last and how often.
 *
 * @property array<string, mixed> $data
 */
final class CollectionRecord extends Model
{
    protected $table = 'factory_collection_records';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['data' => 'array'];
    }

    /** @return BelongsTo<FactoryCollection, $this> */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(FactoryCollection::class, 'collection_id');
    }
}
