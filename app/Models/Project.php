<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class Project extends Model
{
    protected $table = 'tsf_projects';

    protected $guarded = ['id'];

    public function factories(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(FactoryInstance::class, 'project_id'); }
}
