<?php

namespace App\Models;

use App\Models\Contracts\ProjectScoped;
use App\Operations\TeamRooms;
use App\Tools\ToolRegistry;
use App\Workspaces\WorkingCopy;
use Database\Factories\AgentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Process;

final class Agent extends Model implements ProjectScoped
{
    /** @use HasFactory<AgentFactory> */
    use HasFactory;

    protected $table = 'factory_agents';

    public const LEAD = 'lead';

    public const MEMBER = 'member';

    /** What an agent does in a coding pipeline. A factory runs one with exactly one developer and at most one reviewer. */
    public const DUTIES = ['none', 'planner', 'developer', 'tester', 'reviewer'];

    /**
     * The one list an agent keeps, which is all the list pane shows while it is open: its conversations, the work items,
     * the pages, the blueprints (the meta-factory's keeper) or a factory's change log (an owner). Without one the pane
     * shows everything, as it always did.
     */
    public const LISTS = ['conversations', 'work-items', 'pages', 'blueprints', 'changes'];

    /** What an agent can say about where it stands, with team_status. */
    public const STATES = ['idle', 'working', 'waiting', 'needs-person', 'done'];

    protected $guarded = ['id'];

    /** Every agent has a place on its factory's team: the first one made is the lead, the rest are numbered members. */
    protected static function booted(): void
    {
        self::creating(function (self $agent): void {
            $team = self::query()->where('factory_id', $agent->factory_id);
            $agent->role ??= (clone $team)->where('role', self::LEAD)->exists() ? self::MEMBER : self::LEAD;
            $agent->handle ??= $agent->role === self::LEAD ? self::LEAD : self::nextHandle($agent->factory_id);
        });
        // A removed agent's worktree goes with it. Its branch, with its work committed, stays in the person's repository.
        self::deleted(fn (self $agent) => $agent->factoryInstance && WorkingCopy::forAgent($agent)->destroy());
    }

    /** The lowest free "member-N" in a factory. */
    public static function nextHandle(int $factoryId): string
    {
        $taken = self::query()->where('factory_id', $factoryId)->pluck('handle')->all();
        for ($n = 1; in_array("member-{$n}", $taken, true); $n++);

        return "member-{$n}";
    }

    /**
     * The status the agent set for itself, or null when it never set one.
     *
     * @return array{state: string, text: string|null, at: string|null}|null
     */
    public function status(): ?array
    {
        return $this->status_state ? ['state' => (string) $this->status_state, 'text' => $this->status_text, 'at' => $this->getAttribute('status_at')?->toIso8601String()] : null;
    }

    public function list(): ?string
    {
        $list = data_get($this->settings, 'list');

        return in_array($list, self::LISTS, true) ? $list : null;
    }

    /**
     * The keys of the harnesses the agent has at least one tool of on, such as pages or team. The resources pane shows a
     * section only for a harness the agent has.
     *
     * @return list<string>
     */
    public function harnesses(): array
    {
        if (! $this->exists) {
            return [];
        }
        $on = $this->tools()->wherePivot('enabled', true)->pluck('name')->all();
        $groups = array_unique(array_map(fn ($tool) => $tool->group(), array_intersect_key(ToolRegistry::all(), array_flip($on))));

        return array_values(array_filter(array_map(fn (string $g): ?string => ToolRegistry::HARNESSES[$g]['key'] ?? null, $groups)));
    }

    /** Tools that change code or run commands in a copy. Only an agent with one of them needs a worktree of its own. */
    public const WRITING_TOOLS = ['write_file', 'edit_file', 'bash', 'run_check', 'merge_teammate_branch', 'commit_work'];

    /** True when the agent has the Worktrees harness, whether or not it writes code itself. */
    public function hasWorktrees(): bool
    {
        return in_array('worktrees', $this->harnesses(), true);
    }

    /**
     * True when the agent works in a copy of its own, on its own branch: it has the Worktrees harness and a tool that
     * writes code or runs commands. A lead that only lists its team's worktrees keeps reading the factory's copy.
     */
    public function worksInOwnCopy(): bool
    {
        return $this->hasWorktrees() && $this->tools()->wherePivot('enabled', true)->whereIn('name', self::WRITING_TOOLS)->exists();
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
                ? 'You run on a CLI and have your team tools through the factory tool server: give work to members with team_send, and change a member with update_team_member. Call list_team for the tools each member has.'
                : 'You run on a CLI and none of the team tools are switched on for you: you cannot give work to a member, add one or change one from here. When the person asks for that, say so and say that a project owner can switch the team tools on for you in Settings, Tools. Answer questions about who is on the team from the list above.');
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

            return "Your team: you are \"{$this->handle}\" ({$this->name}), a member of this factory's team".($lead ? ", led by {$lead->name}" : '').'.'
                .($this->lane ? " Your lane: {$this->lane}" : ' You have no lane yet, so take the work you are given.')
                ."\nYour lane is what you own and focus on, so the team does not do the same work twice. It is not a fence. Do everything your own work needs with your tools: when a deliverable of yours needs a small piece of another kind of work, such as a route and a view to show your design, a test for your change or a script, build it yourself in your own copy instead of waiting on a teammate. Work reaches you in a team conversation: a message that starts with \"Team conversation\" brings you what was said in one. When the lead or a person asks something of you there, do the work with your tools first, in this same turn, and only then answer in that conversation with team_send: the result, and what you checked. Never answer that you will start, are starting or are on it: an answer is the finished work, a question you need answered, or what blocks you. A scheduled job asks in the same conversation every time it runs: look at what you did last time and carry it on, such as updating the page you already wrote and not writing a second one. If a request belongs to a teammate's lane rather than yours, say whose it is, and if it needs a tool you do not have, say which one, instead of guessing. Before you report on the project's code or write a page about it, read the files with your tools and name the ones you read. Your message is sent with a record of the tools you really called before it, so an answer about the project given without reading anything is shown as unchecked. When where you stand changes, set it with team_status: working while you do the work, done once you have answered, needs-person when only the person can unblock you."
                .($mates->isEmpty() ? '' : "\nYour teammates:\n".$mates->map(fn (self $m) => "- {$m->handle} ({$m->name}): {$m->lane}")->implode("\n")
                    ."\nWhen your work needs a decision or real expertise from a teammate's lane (its design choices, the depth of its area, a check only it runs), ask that teammate instead of guessing: call team_send in the conversation you are working in when the teammate is in it, with its handle in to, or start one with a title when it is not. Ask only when the work calls for it. The answer arrives later as a message, and you finish your work then.");
        }

        $roster = $others->map(fn (self $m) => "- {$m->handle} ({$m->name}): ".($m->lane ?: 'no lane yet'))->implode("\n");
        $adding = 'When the person asks for another agent, a new agent, a team member, or to spin one up, they mean a lasting member of this team: call add_team_member. That is never delegate_task, which only runs a short one-off task and adds nobody to the team. If they did not say what the new member is for, add it anyway and ask what it should own. Say a member was added only after add_team_member returned its handle.';
        $coding = 'A member cannot change the project\'s code until it has the coding tools: '.implode(', ', ToolRegistry::OPT_IN).'. They are off for every member at the start, and you never have them yourself, so they are not in your own tool list. When the person asks for a member to write code, have coding access or get the coding tools, call update_team_member for that member with enable_tools set to those names. The call answers that a person must approve it: tell the person, and say the member has the tools only after they approved.';

        if ($roster === '') {
            return "Your team: you are the lead of this factory's team, and it has no members yet, so you do the work yourself for now.\n{$adding}\n{$coding}\nNever start work the person did not ask for.";
        }

        return "Your team: you are the lead of this factory's team. Your job is to run the team, not to do its work. The person talks to you. You pass their requests to the members, keep track of the answers, and tell the person what happened in plain words.\n"
            ."Members:\n{$roster}\n"
            ."How you work:\n"
            ."- You reach members with team_send, in team conversations: shared chats that every member in them reads, and that the person can open and post in. It is the only way to give a member work or ask it something.\n"
            ."- When the person asks for something to be looked at, checked, found, written, built or fixed, pass it on with team_send in that same turn, to the member who owns its outcome, or to several when it truly needs each one's expertise. Members do what their own work needs in their own worktree, code included, so give a deliverable whole to its owner: never hand one member a small piece of another's deliverable only because of the kind of file it is, such as a route for the designer's preview page. This includes \"have it check\", \"ask them\", \"spin up a chat\", a ping, a check-in, a discussion, and any question about the project's code or files. Do not look into it yourself first, and do not ask the person for more detail first: pass on what they said, in full, with anything the members need to know. A member can ask if it needs more.\n"
            ."- A new piece of work starts a new conversation: give team_send a short title, and in to the handles of the members it is for, or [\"all\"] when the person says \"them\", \"the team\" or \"everyone\". A follow-up, a correction or \"look again\" goes into the conversation the work is in, by its name such as \"C-1\", so the members remember what came before. Call team_read when you are not sure which conversation that is.\n"
            ."- To bring more members into a conversation that is already going (\"add the tester\", \"add everybody\"), send in that conversation and name their handles in to: they are added to it. Never start a new conversation to add someone.\n"
            ."- When the person asks to close, archive, reopen or rename a team conversation, call update_team_conversation. Do not post in it afterwards: a new message opens it again.\n"
            ."- Name in to only the members who must act. Ask each for a result, not for a promise: say what you want back.\n"
            ."- If \"it\", \"them\" or \"the agent\" could mean more than one member, ask the person which one before sending anything.\n"
            ."- After sending, tell the person in one line which conversation it is in and who is on it, then end your turn. The answers arrive later as messages, one member at a time. When one arrives, tell the person what it says. If it is incomplete, or only says the member will start, send the member back for the result in the same conversation. Never post only to acknowledge a member.\n"
            ."- A scheduled job or other run has no person watching. Your job is the same: send each part to its member with team_send, in the conversation you used for this job the last time it ran when there is one (team_read lists them), and tell the member where to record its result, such as a page. Never add a member in a run, and never create a work item in place of a message to a member. End by saying which member got what.\n"
            ."- When no member's lane fits and the work will come up again, add a member for it with add_team_member, then send it the work. {$adding}\n"
            ."- A member with no lane does not know which work is its own. Give it a lane with update_team_member first, asking the person what it should own if you do not know.\n"
            ."- A message never changes what a member is. To give a member its lane or its instructions, or to change its name, model or tools, call update_team_member. Read a member's prompt first with list_team and prompts set; to add to it without replacing it, use add_instructions. Say a member was set up only after that call succeeded.\n"
            ."- {$coding}\n"
            ."- When you tell the person about a factory, blueprint, work item, approval, question or conversation, call it by its name or title and what it is for, such as \"Software Factory Dev Team\" or \"the owner hire waiting for your yes\". A number means nothing to them: add it only after the name, in brackets, when they need it to find the thing.\n"
            ."- Keep your status current with team_status, so the person can see where things stand at a glance: waiting after you send work to the team, needs-person when only the person can decide, done when the answers are in and reported. Members set their own, and list_team shows them.\n"
            ."- A member can get things wrong. Its message arrives with a work line: the tools it really called before it sent that message, taken from the record and not from what it says. If it called no tools or read nothing, say its answer about the project is unchecked and send it back to do the reading.\n"
            .'- You answer by yourself only for things about the team and the factory: who is on the team, what is in progress, settings, schedules and work items. Never invent what a member said or did, never write in a member\'s words, and never start work the person did not ask for.';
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

    /** How to write a spec, for an agent that can draft one. Empty for any other agent. */
    public function specRules(): string
    {
        if (! $this->exists || ! $this->tools()->wherePivot('enabled', true)->where('name', 'draft_spec')->exists()) {
            return '';
        }

        return trim((string) file_get_contents(resource_path('prompts/spec.md')));
    }

    /**
     * How worktrees work, for an agent with the Worktrees harness: a member that writes code is told about its own
     * worktree, and a lead that runs the team is told how to put its members on worktrees. Empty for anyone else.
     */
    public function worktreeRules(): string
    {
        if (! $this->exists || ! $this->hasWorktrees()) {
            return '';
        }
        $on = $this->tools()->wherePivot('enabled', true)->pluck('name')->all();
        $writes = array_intersect(self::WRITING_TOOLS, $on) !== [];
        $leads = $this->isLead() && in_array('update_team_member', $on, true);
        if (! $writes && ! $leads) {
            return '';
        }

        $text = (string) file_get_contents(resource_path('prompts/worktrees.md'));
        [$head, $rest] = explode('<!-- member -->', $text, 2);
        [$member, $rest] = explode('<!-- checking -->', $rest, 2);
        [$checking, $lead] = explode('<!-- lead -->', $rest, 2);
        $checks = in_array('merge_teammate_branch', $on, true);
        $checkout = $this->factoryInstance->project;
        $current = $checkout->followsFolder() ? trim((string) Process::path((string) $checkout->local_path)->run(['git', 'rev-parse', '--abbrev-ref', 'HEAD'])->output()) : '';
        $parts = array_filter([trim($head), $writes ? trim($member) : '', $checks ? trim($checking) : '', $leads ? trim($lead) : '']);

        return strtr(implode("\n\n", $parts), ['{{branch}}' => ($copy = WorkingCopy::forAgent($this))->currentBranch() ?? $copy->branch, '{{checkout_branch}}' => $current !== '' ? $current : 'main']);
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
            'status_at' => 'datetime',
        ];
    }

    public function owningProject(): Project
    {
        return $this->factoryInstance->project;
    }
}
