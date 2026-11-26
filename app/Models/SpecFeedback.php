<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A person's edit of a spec an agent drafted, or a draft they sent back to the lead, with their reason. Before and after
 * hold the spec as {goal, scope, criteria: [{text, kind, check_name, check_arg, files}]}.
 *
 * @property string $kind edit or send_back
 * @property string|null $note
 * @property array<string, mixed>|null $before
 * @property array<string, mixed>|null $after
 * @property Carbon|null $created_at
 */
final class SpecFeedback extends Model implements ProjectScoped
{
    public const KINDS = ['edit', 'send_back'];

    public const UPDATED_AT = null;

    protected $table = 'factory_spec_feedback';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        // A record of what a person said: never changed. A factory's rows go when the factory does (purge).
        self::updating(fn () => throw new LogicException('Spec feedback is append-only.'));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<WorkItem, $this> */
    public function workItem(): BelongsTo
    {
        return $this->belongsTo(WorkItem::class, 'work_item_id');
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

    /**
     * The criteria the person took out and put in, by their text. A criterion whose text stayed but whose check changed
     * counts as changed.
     *
     * @return array{removed: list<string>, added: list<string>, changed: list<string>, goal_changed: bool, scope_changed: bool}
     */
    public function diff(): array
    {
        if ($this->after === null) {
            return ['removed' => [], 'added' => [], 'changed' => [], 'goal_changed' => false, 'scope_changed' => false];
        }
        $index = fn (?array $spec) => collect((array) data_get($spec, 'criteria', []))->keyBy(fn ($c) => trim((string) data_get($c, 'text')));
        [$before, $after] = [$index($this->before), $index($this->after)];
        $how = fn ($c) => [data_get($c, 'kind'), data_get($c, 'check_name'), data_get($c, 'check_arg'), array_values((array) data_get($c, 'files', []))];

        return [
            'removed' => array_values(array_map('strval', $before->keys()->diff($after->keys())->all())),
            'added' => array_values(array_map('strval', $after->keys()->diff($before->keys())->all())),
            'changed' => array_values(array_map('strval', $before->keys()->intersect($after->keys())->filter(fn ($text) => $how($before[$text]) !== $how($after[$text]))->all())),
            'goal_changed' => trim((string) data_get($this->before, 'goal')) !== trim((string) data_get($this->after, 'goal')),
            'scope_changed' => data_get($this->before, 'scope') != data_get($this->after, 'scope'),
        ];
    }
}
