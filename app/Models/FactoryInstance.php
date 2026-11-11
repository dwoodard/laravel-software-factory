<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class FactoryInstance extends Model
{
    protected $table = 'tsf_factories';

    protected $guarded = ['id'];

    public function agents(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(Agent::class, 'factory_id'); }

    public function workItems(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(WorkItem::class, 'factory_id'); }

    public function project(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(Project::class); }
}
