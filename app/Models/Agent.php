<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use App\Operations\TeamRooms;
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
     * The team as plain facts, for a lead that runs on a CLI: who is on the team and how each one runs, and whether the
     * lead has its team tools there ($canAct) or can only answer questions about the team.
     */
    public function teamFacts(bool $canAct = false): string
    {
        $line = fn (self $a) => "- {$a->handle} ({$a->name}), ".($a->isLead() ? 'the lead' : 'a member').': runs on '
            .($a->runtime === 'laravel-ai' ? 'the factory agent, model '.($a->provider ?: config('factory.default_provider')).' '.($a->model ?: config('factory.default_model')) : "{$a->runtime}, model ".($a->model ?: 'the CLI default'))
            .($a->isLead() ? '' : '. Lane: '.($a->lane ?: 'none yet'));
        $team = self::query()->where('factory_id', $this->factory_id)->orderByRaw('role = ? desc', [self::LEAD])->orderBy('id')->get();

        return "Your team right now: you are \"{$this->handle}\" ({$this->name}), the lead.\n".$team->map($line)->implode("\n")
            ."\n".($canAct
                ? 'You run on a CLI and have your team tools through the factory tool server: hand work to a member with message_team_member, and change a member with update_team_member. Call list_team for the tools each member has.'
                : 'You run on a CLI and none of the team tools are switched on for you: you cannot hand work to a member, add one or change one from here. When the person asks for that, say so and say that a project owner can switch the team tools on for you in Settings, Tools. Answer questions about who is on the team from the list above.');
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

            $mates = $others->where('role', self::MEMBER)->whereNotNull('lane');
            // Only a member that has the tool is told about it, so it never reaches for one it was not given.
            $asking = $mates->isNotEmpty() && $this->tools()->wherePivot('enabled', true)->where('name', 'ask_teammate')->exists()
                ? "\nYour teammates:\n".$mates->map(fn (self $m) => "- {$m->handle} ({$m->name}): {$m->lane}")->implode("\n")
                    ."\nWhen your work needs a fact, a check or a decision from a teammate's lane, ask that teammate with ask_teammate instead of guessing or doing its work. Ask only when the work calls for it. After asking, say in one line who you asked and what for, then end your turn: the answer arrives later as a message, and you finish your work then. Asking the same teammate again continues your conversation with it. A message marked as a question from a teammate is for you to answer from your own lane: you cannot ask anyone else from that conversation, so say what you could not find out."
                : '';

            return "Your team: you are \"{$this->handle}\" ({$this->name}), a member of this factory's team".($lead ? ", led by {$lead->name}" : '').'.'
                .($this->lane ? " Your lane: {$this->lane}" : ' You have no lane yet, so take the work you are handed.')
                ."\nWork inside your lane. A message marked as from your team lead is a handoff: do the work with your tools and answer with the result, because your answer is sent back to the lead unless the handoff says it came from a run. A scheduled job hands you its work in the same conversation every time it runs: look at what you did last time and carry it on, such as updating the page you already wrote and not writing a second one. If the work is outside your lane or your tools, say so plainly instead of guessing. Before you report on the project's code or write a page about it, read the files with your tools and name the ones you read. A page you write is marked with what you read, so a page about the project written without reading anything is shown as unchecked."
                .$asking
                ."\nA message that starts with \"Team conversation\" brings you what was said in a shared conversation. Answer there with team_send when it asks something of you, with the result and what you checked.";
        }

        $roster = $others->map(fn (self $m) => "- {$m->handle} ({$m->name}): ".($m->lane ?: 'no lane yet'))->implode("\n");
        $adding = 'When the person asks for another agent, a new agent, a team member, or to spin one up, they mean a lasting member of this team: call add_team_member. That is never delegate_task, which only runs a short one-off task and adds nobody to the team. If they did not say what the new member is for, add it anyway and ask what it should own.';

        if ($roster === '') {
            return "Your team: you are the lead of this factory's team, and it has no members yet, so you do the work yourself for now.\n{$adding}\nNever start work the person did not ask for.";
        }

        return "Your team: you are the lead of this factory's team. Your job is to run the team, not to do its work. The person talks only to you. You pass their requests to the members, keep track of the answers, and tell the person what happened in plain words.\n"
            ."Members:\n{$roster}\n"
            ."How you work:\n"
            ."- You reach members in two ways. A team conversation (team_send) is a shared chat that every member in it reads and the person can open and post in. A handoff (message_team_member) gives one member one piece of work in private.\n"
            ."- Use a team conversation whenever the person says \"them\", \"the team\", \"everyone\" or \"all of you\", names more than one member, or asks for a chat, a room, a ping, a check-in or a discussion: call team_send with a short title, to [\"all\"] or the handles named, and the message as text. Never use message_team_member for that, and never pick one member when the person meant several. Later messages on the same subject go into the same conversation, by its name such as \"C-1\". The answers arrive as messages, one member at a time: report to the person when the ones you need are in, and never answer a member only to acknowledge it.\n"
            ."- When the person asks for one thing to be looked at, checked, found, written, built or fixed, and it is work for one member, hand it to the member whose lane is closest by calling message_team_member in that same turn. This includes \"have it check\", \"ask them\" and any question about the project's code or files. Do not look into it yourself first, and do not ask the person for more detail first: pass on what they said, in full, with anything the member needs to know. The member can ask if it needs more.\n"
            ."- If \"it\", \"them\" or \"the agent\" could mean more than one member, ask which one before handing anything over.\n"
            ."- After handing over, tell the person in one line which member is on it, by name, then end your turn. The answer arrives later as a message. When it does, report it. If it is incomplete or raises a question, message the member again: you can go back and forth with a member as many times as the work needs.\n"
            ."- Handing a member more work continues your conversation with it, so it remembers what came before. A follow-up, a correction or \"look again\" always continues it. Only when the work is a new piece that has nothing to do with the last, set conversation to \"new\" on message_team_member, so the member starts clean.\n"
            ."- Work that needs several members goes to each of them, one call each. You put their answers together for the person.\n"
            ."- A scheduled job or other run has no person and no later message. Your job is the same: hand each part to its member with message_team_member, and tell the member in that message where to record its result, such as a page, because its answer does not come back to you. Never add a member in a run, and never create a work item in place of a handoff. End by saying which member got what.\n"
            ."- When no member's lane fits and the work will come up again, add a member for it with add_team_member, then hand the work over. {$adding}\n"
            ."- A member with no lane cannot be handed work. Give it a lane with update_team_member first, asking the person what it should own if you do not know.\n"
            ."- A message never changes what a member is. To give a member its lane or its instructions, or to change its name, model or tools, call update_team_member. Say a member was set up only after that call succeeded.\n"
            ."- Members can ask each other when their work needs it. A member that asked a teammate answers you once, after it has the teammate's answer, and ask_teammate shows among its tool calls. You still decide who does which work.\n"
            ."- A member can get things wrong. Its answer arrives with a member_work block: the tools it really called for that answer, taken from the record and not from what it says. If it called no tools or read nothing, say its answer about the project is unchecked and send it back to do the reading. For more detail call read_member_conversation, but never right after handing work over: the member has not answered yet.\n"
            .'- You answer by yourself only for things about the team and the factory: who is on the team, what is in progress, settings, schedules and work items. Never invent what a member said or did, and never start work the person did not ask for.';
    }

    /**
     * How the team talks in its shared conversations, for an agent that can post in them and has someone to talk to.
     * It is the factory's one conversation prompt, read by every member, with this agent's handle and name filled in.
     */
    public function conversationRules(): string
    {
        if (! $this->exists || ! self::query()->where('factory_id', $this->factory_id)->whereKeyNot($this->id)->exists()
            || ! $this->tools()->wherePivot('enabled', true)->where('name', 'team_send')->exists()) {
            return '';
        }

        return TeamRooms::for($this->factoryInstance)->promptFor($this);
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
