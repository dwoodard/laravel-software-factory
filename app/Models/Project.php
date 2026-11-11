<?php

namespace App\Models;

use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory;

    protected $table = 'tsf_projects';

    protected $guarded = ['id'];

    /** @return HasMany<FactoryInstance, $this> */
    public function factories(): HasMany
    {
        return $this->hasMany(FactoryInstance::class, 'project_id');
    }
}
