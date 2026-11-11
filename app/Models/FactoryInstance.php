<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use Database\Factories\FactoryInstanceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class FactoryInstance extends Model implements ProjectScoped
{
    /** @use HasFactory<FactoryInstanceFactory> */
    use HasFactory;

    protected $table = 'lsf_factories';

    protected $guarded = ['id'];

    /** @return HasMany<Agent, $this> */
    public function agents(): HasMany
    {
        return $this->hasMany(Agent::class, 'factory_id');
    }

    /** @return HasMany<WorkItem, $this> */
    public function workItems(): HasMany
    {
        return $this->hasMany(WorkItem::class, 'factory_id');
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'settings' => 'array',
        ];
    }

    public function owningProject(): Project
    {
        return $this->project;
    }
}
