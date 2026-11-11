<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

final class Project extends Model implements ProjectScoped
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory, HasUuids;

    protected $table = 'factory_projects';

    protected $guarded = ['id'];

    /** @return HasMany<FactoryInstance, $this> */
    public function factories(): HasMany
    {
        return $this->hasMany(FactoryInstance::class, 'project_id');
    }

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function owningProject(): Project
    {
        return $this;
    }

    /** @return BelongsToMany<User, $this> */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'factory_project_user', 'project_id', 'user_id')->withPivot('role')->withTimestamps();
    }

    /**
     * @param  Builder<Project>  $query
     * @return Builder<Project>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->isFactoryAdmin() ? $query : $query->whereHas('members', fn ($q) => $q->whereKey($user->id));
    }

    public function roleOf(User $user): ?string
    {
        return DB::table('factory_project_user')->where('project_id', $this->id)->where('user_id', $user->id)->value('role');
    }
}
