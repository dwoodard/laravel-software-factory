<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A template-change job: a capability that takes code, carried from request to an active blueprint version.
 *
 * @property list<string> $tools
 * @property list<string>|null $agents
 * @property list<array{step: string, at: string, by: string, note: string|null}>|null $steps
 * @property list<array{path: string, insertions: int, deletions: int}>|null $files
 * @property list<array{check: string, command: string, exit_code: int|null, timed_out: bool, output: string}>|null $checks
 */
final class TemplateChange extends Model
{
    /** The job's steps in order, and the statuses that mean each is done. */
    public const STEPS = ['draft', 'build', 'review', 'ask', 'land', 'activate'];

    public const OPEN = ['requested', 'building', 'in_review', 'accepted', 'landed'];

    protected $table = 'factory_template_changes';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['tools' => 'array', 'agents' => 'array', 'steps' => 'array', 'files' => 'array', 'checks' => 'array', 'blueprint_version' => 'integer'];
    }

    /** @return BelongsTo<WorkItem, $this> */
    public function workItem(): BelongsTo
    {
        return $this->belongsTo(WorkItem::class);
    }

    /** @return BelongsTo<FactoryInstance, $this> */
    public function builder(): BelongsTo
    {
        return $this->belongsTo(FactoryInstance::class, 'builder_factory_id');
    }

    /** The keeper writes the code itself, in the meta-factory's copy, and a person's one yes accepts it. */
    public function isDirect(): bool
    {
        return $this->mode === 'direct';
    }

    /** Add a step to the job's record. */
    public function logStep(string $step, string $by, ?string $note = null): void
    {
        $this->update(['steps' => [...($this->steps ?? []), ['step' => $step, 'at' => now()->toIso8601String(), 'by' => $by, 'note' => $note]]]);
    }
}
