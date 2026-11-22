<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use Database\Factories\AgentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class Agent extends Model implements ProjectScoped
{
    /** @use HasFactory<AgentFactory> */
    use HasFactory;

    protected $table = 'factory_agents';

    public const LEAD = 'lead';

    public const MEMBER = 'member';

    protected $guarded = ['id'];

    /** Every agent has a place on its factory's team: the first one made is the lead, the rest are numbered members. */
    protected static function booted(): void
    {
        self::creating(function (self $agent): void {
            $team = self::query()->where('factory_id', $agent->factory_id);
            $agent->role ??= (clone $team)->where('role', self::LEAD)->exists() ? self::MEMBER : self::LEAD;
            $agent->handle ??= $agent->role === self::LEAD ? self::LEAD : self::nextHandle($agent->factory_id);
        });
    }

    /** The lowest free "member-N" in a factory. */
    public static function nextHandle(int $factoryId): string
    {
        $taken = self::query()->where('factory_id', $factoryId)->pluck('handle')->all();
        for ($n = 1; in_array("member-{$n}", $taken, true); $n++);

        return "member-{$n}";
    }

    public function isLead(): bool
    {
        return $this->role === self::LEAD;
    }

    /**
     * What an agent is told about its team, added to its own prompt on every turn. It is built from the team as it is
     * now, so a member added a minute ago is already in the lead's roster and nothing stored goes stale.
     */
    public function teamRules(): string
    {
        $others = self::query()->where('factory_id', $this->factory_id)->whereKeyNot($this->id)->orderBy('id')->get();

        if (! $this->isLead()) {
            $lead = $others->firstWhere('role', self::LEAD);

            return "Your team: you are \"{$this->handle}\" ({$this->name}), a member of this factory's team".($lead ? ", led by {$lead->name}" : '').'.'
                .($this->lane ? " Your lane: {$this->lane}" : ' You have no lane yet, so take the work you are handed.')
                ."\nWork inside your lane. A message marked as from your team lead is a handoff: do the work with your tools and answer with the result, because your answer is sent back to the lead. If the work is outside your lane or your tools, say so plainly instead of guessing.";
        }

        $roster = $others->map(fn (self $m) => "- {$m->handle} ({$m->name}): ".($m->lane ?: 'no lane yet'))->implode("\n");

        return "Your team: you are the lead of this factory's team. The person talks to you, and you keep them informed in plain words.\n"
            .($roster !== '' ? "Members:\n{$roster}\n" : "There are no members yet.\n")
            .'When work fits a member\'s lane, hand it over with message_team_member instead of doing it yourself, then end your turn: the reply arrives later as a message, and you report it to the person. When no member fits and the work will come up again, add one with add_team_member and give it a clear lane. Do small one-off things yourself. Never invent what a member said or did.';
    }

    /** @return BelongsTo<FactoryInstance, $this> */
    public function factoryInstance(): BelongsTo
    {
        return $this->belongsTo(FactoryInstance::class, 'factory_id');
    }

    /** @return BelongsToMany<ToolDefinition, $this> */
    public function tools(): BelongsToMany
    {
        return $this->belongsToMany(ToolDefinition::class, 'factory_agent_tool', 'agent_id', 'tool_id')->withPivot('enabled');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'context' => 'array',
        ];
    }

    public function owningProject(): Project
    {
        return $this->factoryInstance->project;
    }
}
