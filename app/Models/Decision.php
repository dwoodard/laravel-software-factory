<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A question an agent put to a person, with the options it offered and, once given, the person's answer.
 *
 * @property Carbon|null $answered_at
 * @property list<string>|null $options the choices the agent offered, or null for an open question
 */
final class Decision extends Model implements ProjectScoped
{
    protected $table = 'factory_decisions';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'options' => 'array',
            'answered_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<FactoryInstance, $this> */
    public function factoryInstance(): BelongsTo
    {
        return $this->belongsTo(FactoryInstance::class, 'factory_id');
    }

    /** @return BelongsTo<Agent, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function owningProject(): Project
    {
        return $this->factoryInstance->project;
    }
}
