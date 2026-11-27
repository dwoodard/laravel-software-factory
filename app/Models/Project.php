<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use App\Workspaces\Workspace;
use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @property array<string, string>|null $commands The named commands an owner set for the project, such as setup and test.
 */
final class Project extends Model implements ProjectScoped
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory, HasUuids;

    protected $table = 'factory_projects';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['commands' => 'array'];
    }

    protected static function booted(): void
    {
        // The copy of the code is named by the project's id, and ids can be reused. Leaving it would show a later project someone else's code.
        // Each factory removes its own contents first. Left to the database, a project with a team in it cascades through too many tables.
        self::deleting(fn (self $project) => $project->factories()->get()->each->delete());
        self::deleted(fn (self $project) => Workspace::for($project)->destroy());
    }

    /**
     * Where the server gets this project's code from: the folder on this machine when an administrator registered one and it is
     * still a git checkout, otherwise the repository URL. Either is just a git source, so the clone and the fetches work the same.
     */
    public function workspaceSource(): ?string
    {
        return $this->followsFolder() ? (string) $this->local_path : ($this->repository_url ?: null);
    }

    /** True when an administrator registered a folder for this project and it is still a git checkout on this machine. */
    public function followsFolder(): bool
    {
        $path = (string) $this->local_path;

        return $path !== '' && is_dir($path.'/.git');
    }

    /** @return HasMany<FactoryInstance, $this> */
    public function factories(): HasMany
    {
        return $this->hasMany(FactoryInstance::class, 'project_id');
    }

    /** A slug for a new factory here. Two factories in a project may share a name, so the slug gets a number when it is taken. */
    public function uniqueFactorySlug(string $name): string
    {
        $base = Str::slug($name) ?: 'factory';
        for ($slug = $base, $n = 2; $this->factories()->where('slug', $slug)->exists(); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }

    /** A name for a new factory when the person gave none: its template's, numbered when one by that name is here. */
    public function defaultFactoryName(string $base): string
    {
        for ($name = $base, $n = 2; $this->factories()->where('name', $name)->exists(); $n++) {
            $name = "{$base} {$n}";
        }

        return $name;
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
