<?php

namespace App\Tools;

use App\Models\FactoryCollection;
use App\Models\FactoryInstance;
use App\Models\ToolDefinition;
use App\Tools\Platform\Coding\Bash;
use App\Tools\Platform\Coding\CommitWork;
use App\Tools\Platform\Coding\EditFile;
use App\Tools\Platform\Coding\ListChecks;
use App\Tools\Platform\Coding\RunCheck;
use App\Tools\Platform\Coding\ShowDiff;
use App\Tools\Platform\Coding\WriteFile;
use App\Tools\Platform\Cron\CreateCronJob;
use App\Tools\Platform\Cron\DeleteCronJob;
use App\Tools\Platform\Cron\ListCronJobs;
use App\Tools\Platform\Identity\AgentIdentity;
use App\Tools\Platform\Interface\FocusUi;
use App\Tools\Platform\Meta\BuildCapability;
use App\Tools\Platform\Meta\CaptureFactory;
use App\Tools\Platform\Meta\ChangeBlueprint;
use App\Tools\Platform\Meta\ChangeFactory;
use App\Tools\Platform\Meta\CloneBlueprint;
use App\Tools\Platform\Meta\DeclineTemplateChange;
use App\Tools\Platform\Meta\FactoryOpen;
use App\Tools\Platform\Meta\FactoryRegistry;
use App\Tools\Platform\Meta\HireFactoryOwner;
use App\Tools\Platform\Meta\LandCapability;
use App\Tools\Platform\Meta\ListBlueprints;
use App\Tools\Platform\Meta\ListFactories;
use App\Tools\Platform\Meta\ListTemplateChanges;
use App\Tools\Platform\Meta\MailboxList;
use App\Tools\Platform\Meta\MailboxRead;
use App\Tools\Platform\Meta\MailboxSend;
use App\Tools\Platform\Meta\ProposeBackport;
use App\Tools\Platform\Meta\ReadBlueprint;
use App\Tools\Platform\Meta\ReadFactory;
use App\Tools\Platform\Meta\RequestCapability;
use App\Tools\Platform\Meta\RetireFactory;
use App\Tools\Platform\Meta\RunJob;
use App\Tools\Platform\Meta\SpinUpFactory;
use App\Tools\Platform\Meta\SubmitCapability;
use App\Tools\Platform\Pages\CreateFolder;
use App\Tools\Platform\Pages\DeletePage;
use App\Tools\Platform\Pages\ListPages;
use App\Tools\Platform\Pages\MovePage;
use App\Tools\Platform\Pages\ReadPage;
use App\Tools\Platform\Pages\WritePage;
use App\Tools\Platform\Preferences\CreateUserPreference;
use App\Tools\Platform\Preferences\DeleteUserPreference;
use App\Tools\Platform\Preferences\ReadUserPreferences;
use App\Tools\Platform\Preferences\UpdateUserPreference;
use App\Tools\Platform\Settings\GetSettings;
use App\Tools\Platform\Settings\ListModels;
use App\Tools\Platform\Settings\SetTheme;
use App\Tools\Platform\Settings\UpdateSettings;
use App\Tools\Platform\Subagents\DelegateTask;
use App\Tools\Platform\Subagents\GetSubagentRun;
use App\Tools\Platform\Team\AddTeamMember;
use App\Tools\Platform\Team\AskPerson;
use App\Tools\Platform\Team\InterruptMember;
use App\Tools\Platform\Team\ListTeam;
use App\Tools\Platform\Team\RemoveTeamMember;
use App\Tools\Platform\Team\TeamRead;
use App\Tools\Platform\Team\TeamSend;
use App\Tools\Platform\Team\TeamStatus;
use App\Tools\Platform\Team\TeamWithdraw;
use App\Tools\Platform\Team\UpdateTeamConversation;
use App\Tools\Platform\Team\UpdateTeamMember;
use App\Tools\Platform\WorkItems\ClearWorkItems;
use App\Tools\Platform\WorkItems\CreateWorkItem;
use App\Tools\Platform\WorkItems\DraftSpec;
use App\Tools\Platform\WorkItems\GetWorkItem;
use App\Tools\Platform\WorkItems\JudgeCriterion;
use App\Tools\Platform\WorkItems\ListWorkItems;
use App\Tools\Platform\Workspace\ListFiles;
use App\Tools\Platform\Workspace\ReadFile;
use App\Tools\Platform\Workspace\SearchFiles;
use App\Tools\Platform\Worktrees\ListWorktrees;
use App\Tools\Platform\Worktrees\MergeTeammateBranch;
use App\Tools\Platform\Worktrees\MergeToMain;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Validator;

/** The tools this platform ships. The database table records which are approved and which an agent may use. */
final class ToolRegistry
{
    /** @var list<class-string<FactoryTool>> */
    private const TOOLS = [ListWorkItems::class, CreateWorkItem::class, ClearWorkItems::class, ListPages::class, ReadPage::class, WritePage::class, DeletePage::class, ListCronJobs::class, CreateCronJob::class, DeleteCronJob::class, SetTheme::class, GetSettings::class, UpdateSettings::class, ListModels::class, MovePage::class, CreateFolder::class, ListFiles::class, ReadFile::class, SearchFiles::class, DelegateTask::class, GetSubagentRun::class, ListTeam::class, AddTeamMember::class, UpdateTeamMember::class, RemoveTeamMember::class, TeamSend::class, TeamRead::class, TeamStatus::class, CreateUserPreference::class, ReadUserPreferences::class, UpdateUserPreference::class, DeleteUserPreference::class, WriteFile::class, EditFile::class, Bash::class, AskPerson::class, InterruptMember::class, ListChecks::class, RunCheck::class, DraftSpec::class, GetWorkItem::class, JudgeCriterion::class, ShowDiff::class, UpdateTeamConversation::class, ListBlueprints::class, ReadBlueprint::class, CloneBlueprint::class, ChangeBlueprint::class, SpinUpFactory::class, ListFactories::class, ReadFactory::class, HireFactoryOwner::class, ChangeFactory::class, ProposeBackport::class, MailboxSend::class, MailboxList::class, MailboxRead::class, FactoryRegistry::class, FocusUi::class, RequestCapability::class, ListTemplateChanges::class, LandCapability::class, RetireFactory::class, RunJob::class, TeamWithdraw::class, AgentIdentity::class, FactoryOpen::class, DeclineTemplateChange::class, BuildCapability::class, SubmitCapability::class, ListWorktrees::class, MergeTeammateBranch::class, CaptureFactory::class, CommitWork::class, MergeToMain::class];

    /**
     * The tools a new agent starts with when config('factory.default_tools') is '*'. Every other registered tool starts
     * off for every agent: a blueprint or preset names it, or a person switches it on in Settings, Tools. A new tool
     * belongs here only when every agent in every factory should have it, so a new harness reaches only the factories
     * whose blueprint names it.
     */
    public const CORE = ['list_work_items', 'create_work_item', 'clear_work_items', 'get_work_item', 'list_pages', 'read_page', 'write_page', 'delete_page', 'move_page', 'create_folder', 'list_cron_jobs', 'create_cron_job', 'delete_cron_job', 'set_theme', 'get_settings', 'update_settings', 'list_models', 'list_files', 'read_file', 'search_files', 'delegate_task', 'get_subagent_run', 'list_team', 'add_team_member', 'update_team_member', 'remove_team_member', 'interrupt_member', 'update_team_conversation', 'team_send', 'team_read', 'team_status', 'team_withdraw', 'ask_person', 'create_user_preference', 'read_user_preferences', 'update_user_preference', 'delete_user_preference', 'draft_spec', 'show_diff', 'agent_identity'];

    /** Tools for changing the team. A new factory gives them to its lead only, and the operations refuse a member that calls them. Every agent can message the team. */
    public const TEAM = ['list_team', 'add_team_member', 'update_team_member', 'remove_team_member', 'interrupt_member', 'update_team_conversation'];

    /**
     * Tools that change code or run commands. No agent starts with them: a person switches each one on in Settings,
     * Tools, for the agent that should have it.
     */
    public const OPT_IN = ['write_file', 'edit_file', 'bash', 'list_checks', 'run_check', 'judge_criterion', 'commit_work'];

    /**
     * The meta-factory's tools: blueprints, other factories, owners, backports and the mailbox. No agent starts with them:
     * the meta blueprint switches them on for its own team.
     */
    public const META = ['factory_registry', 'list_blueprints', 'read_blueprint', 'clone_blueprint', 'change_blueprint', 'spin_up_factory', 'list_factories', 'read_factory', 'hire_factory_owner', 'change_factory', 'propose_backport', 'mailbox_send', 'mailbox_list', 'mailbox_read', 'request_capability', 'list_template_changes', 'land_capability', 'retire_factory', 'run_job', 'factory_open', 'decline_template_change', 'build_capability', 'submit_capability', 'capture_factory'];

    /** Tools that act on the person's screen. No agent starts with them: a blueprint or a person switches them on. */
    public const INTERFACE = ['focus_ui'];

    /** Tools a new factory gives its lead and no member: the lead turns requests into specs. A person can switch them on for anyone. */
    public const LEAD = ['draft_spec'];

    /**
     * The harnesses: each tool group is one, with a short key and what it lets an agent do. The Harness tab and a
     * blueprint's system view read them from here. Factory is the core every agent has, with no tools of its own.
     */
    public const HARNESSES = [
        'Factory' => ['key' => 'factory', 'about' => "The agent's identity, mission and workspace, from its prompt and the factory's. Always on.", 'core' => true],
        'Agent identity' => ['key' => 'identity', 'about' => 'The agent reads or sets its own name, and names itself when you ask it to.'],
        'Coding tools' => ['key' => 'coding-tools', 'about' => "The agent writes and edits files and runs the project's checks in the factory's own working copy. Off for every agent until a person switches it on."],
        'Pages' => ['key' => 'pages', 'about' => 'The agent keeps the list on the left current: it reads, writes, moves and deletes pages.'],
        'Workspace' => ['key' => 'workspace', 'about' => "The agent lists, reads and searches the project's files. It cannot change them."],
        'Work items' => ['key' => 'work-items', 'about' => 'The agent lists and creates work items, drafts their specs and clears them.'],
        'Team' => ['key' => 'team', 'about' => 'The agent talks to the rest of the team in conversations, asks the person to decide, and withdraws a question that no longer applies. The lead also adds, changes and removes members.'],
        'Factory mailbox' => ['key' => 'mailbox', 'about' => "The agent sends a message to another factory's lead on this server and reads the answer. A message carries no approval or permission."],
        'Meta factory' => ['key' => 'meta', 'about' => 'The agent keeps the blueprints new factories start from and their changes, lands each change, spins up empty factories, opens and retires them, and runs its jobs.'],
        'Factory control' => ['key' => 'control', 'about' => 'The agent does what you do in this interface: its own settings and model, the theme, scheduled jobs, and pointing your screen at something.'],
        'Subagents' => ['key' => 'subagents', 'about' => 'The agent hands one task to a one-off subagent with its own tools and a time and tool-call budget code enforces, and reads its result.'],
        'Worktrees' => ['key' => 'worktrees', 'about' => "The agent writes code in a git worktree of its own, on its own branch, so no two agents change each other's files, and it lists every agent's worktree with its branch and link. Off until a blueprint or a person switches it on."],
        'User preferences' => ['key' => 'preferences', 'about' => 'The agent keeps and reads what the people here want more or less of, loaded into its context.'],
    ];

    /**
     * The names of the registered tools in the harnesses with these keys, such as pages or work-items.
     *
     * @param  array<array-key, mixed>  $keys
     * @return list<string>
     */
    public static function harnessTools(array $keys): array
    {
        $groups = array_keys(array_filter(self::HARNESSES, fn (array $h): bool => in_array($h['key'], $keys, true)));

        return array_keys(array_filter(self::all(), fn (FactoryTool $tool): bool => in_array($tool->group(), $groups, true)));
    }

    /** @return array<string, FactoryTool> keyed by name */
    public static function all(): array
    {
        $tools = [];
        foreach (self::TOOLS as $class) {
            $tools[$class::name()] = app($class);
        }

        return $tools;
    }

    /**
     * The registered tools outside the core: no agent has one unless a blueprint, a preset or a person turned it on.
     *
     * @return list<string>
     */
    public static function optional(): array
    {
        return array_values(array_diff(array_keys(self::all()), self::CORE));
    }

    /** A tool by name: a registered one, or, given a factory, one of its collections' tools. */
    public static function find(string $name, ?FactoryInstance $factory = null): ?FactoryTool
    {
        return ($factory ? self::forFactory($factory) : self::all())[$name] ?? null;
    }

    /** The name the model calls and the database stores: the class's, or for a collection tool, its own. */
    public static function nameOf(FactoryTool $tool): string
    {
        return $tool instanceof NamedByInstance ? $tool->toolName() : $tool::name();
    }

    /**
     * Every tool this factory's agents can be given: the registered ones, and four for each of its collections.
     *
     * @return array<string, FactoryTool> keyed by name
     */
    public static function forFactory(FactoryInstance $factory): array
    {
        $tools = self::all();
        foreach (FactoryCollection::query()->where('factory_id', $factory->id)->orderBy('id')->get() as $collection) {
            foreach (CollectionTool::ACTIONS as $action) {
                $tool = new CollectionTool($collection, $action);
                $tools[$tool->toolName()] ??= $tool;
            }
        }

        return $tools;
    }

    /**
     * Register a collection's four tools in the database so they can be switched on for agents. A person giving a factory
     * the collection is the approval, so they are approved when first registered, as a shipped tool is. Rows carry the
     * collection's key so a factory's Tools tab shows only its own collections' tools.
     *
     * @return list<int> the tool ids
     */
    public static function syncCollection(FactoryCollection $collection): array
    {
        $ids = [];
        foreach (CollectionTool::ACTIONS as $action) {
            $tool = new CollectionTool($collection, $action);
            $definition = ToolDefinition::query()->firstOrNew(['name' => $tool->toolName(), 'version' => $tool->version()]);
            $definition->setAttribute('contract', self::contract($tool) + ['collection' => $collection->key]);
            $definition->exists || $definition->approved = true;
            $definition->save();
            $ids[] = $definition->id;
        }

        return $ids;
    }

    /**
     * Make the database match the code. A built-in tool is approved when it is first registered, because it ships with the
     * platform. After that its approval is an administrator's call: a sync never approves a tool that was revoked.
     */
    public static function sync(): void
    {
        foreach (self::all() as $name => $tool) {
            $definition = ToolDefinition::query()->firstOrNew(['name' => $name, 'version' => $tool->version()]);
            $definition->setAttribute('contract', self::contract($tool));
            if (! $definition->exists) {
                $definition->approved = true;
            }
            $definition->save();
        }
    }

    /** @return array<string, mixed> what the database keeps about a tool, for the Tools tab */
    private static function contract(FactoryTool $tool): array
    {
        return ['group' => $tool->group(), 'description' => $tool->description(), 'read_only' => $tool->readOnly(), 'schema' => self::describe($tool), 'params' => self::params($tool)];
    }

    /**
     * A tool's arguments as a JSON Schema object, for a client that is told its tools in that form.
     *
     * @return array<string, mixed>
     */
    public static function inputSchema(FactoryTool $tool): array
    {
        $properties = self::describe($tool);
        $required = array_values(array_map(fn (array $p) => $p['name'], array_filter(self::params($tool), fn (array $p) => $p['required'])));

        return ['type' => 'object', 'properties' => $properties === [] ? (object) [] : $properties] + ($required === [] ? [] : ['required' => $required]);
    }

    /** @return list<array{name: string, type: string, required: bool}> */
    public static function paramsOf(FactoryTool $tool): array
    {
        return self::params($tool);
    }

    /** @return list<array{name: string, type: string, required: bool}> */
    private static function params(FactoryTool $tool): array
    {
        $rules = $tool->rules();
        $params = [];
        foreach (self::describe($tool) as $name => $type) {
            $params[] = ['name' => (string) $name, 'type' => (string) ($type['type'] ?? 'any'), 'required' => in_array('required', (array) ($rules[$name] ?? []), true)];
        }

        return $params;
    }

    /** @return array<string, mixed> */
    private static function describe(FactoryTool $tool): array
    {
        return collect($tool->schema(new JsonSchemaTypeFactory))->map(fn ($type) => $type->toArray())->all();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function validate(FactoryTool $tool, array $input): array
    {
        return Validator::validate($input, $tool->rules());
    }
}
