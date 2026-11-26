<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property array<string, mixed>|null $evidence what an agent read before it wrote the page
 *
 * Deleting a page keeps its row, marked deleted, so a person can undo it. A factory's purge removes it for good.
 */
final class Page extends Model implements ProjectScoped
{
    use SoftDeletes;

    protected $table = 'factory_pages';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['evidence' => 'array'];
    }

    /** @return BelongsTo<FactoryInstance, $this> */
    public function factoryInstance(): BelongsTo
    {
        return $this->belongsTo(FactoryInstance::class, 'factory_id');
    }

    public function owningProject(): Project
    {
        return $this->factoryInstance->project;
    }
}
