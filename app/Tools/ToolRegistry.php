<?php

namespace App\Tools;

use App\Models\ToolDefinition;
use App\Tools\Platform\Coding\Bash;
use App\Tools\Platform\Coding\EditFile;
use App\Tools\Platform\Coding\WriteFile;
use App\Tools\Platform\Cron\CreateCronJob;
use App\Tools\Platform\Cron\DeleteCronJob;
use App\Tools\Platform\Cron\ListCronJobs;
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
use App\Tools\Platform\Team\AskTeammate;
use App\Tools\Platform\Team\ListTeam;
use App\Tools\Platform\Team\MessageTeamMember;
use App\Tools\Platform\Team\ReadMemberConversation;
use App\Tools\Platform\Team\RemoveTeamMember;
use App\Tools\Platform\Team\TeamRead;
use App\Tools\Platform\Team\TeamSend;
use App\Tools\Platform\Team\UpdateTeamMember;
use App\Tools\Platform\WorkItems\ClearWorkItems;
use App\Tools\Platform\WorkItems\CreateWorkItem;
use App\Tools\Platform\WorkItems\ListWorkItems;
use App\Tools\Platform\Workspace\ListFiles;
use App\Tools\Platform\Workspace\ReadFile;
use App\Tools\Platform\Workspace\SearchFiles;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Validator;

/** The tools this platform ships. The database table records which are approved and which an agent may use. */
final class ToolRegistry
{
    /** @var list<class-string<FactoryTool>> */
    private const TOOLS = [ListWorkItems::class, CreateWorkItem::class, ClearWorkItems::class, ListPages::class, ReadPage::class, WritePage::class, DeletePage::class, ListCronJobs::class, CreateCronJob::class, DeleteCronJob::class, SetTheme::class, GetSettings::class, UpdateSettings::class, ListModels::class, MovePage::class, CreateFolder::class, ListFiles::class, ReadFile::class, SearchFiles::class, DelegateTask::class, GetSubagentRun::class, ListTeam::class, AddTeamMember::class, MessageTeamMember::class, UpdateTeamMember::class, RemoveTeamMember::class, ReadMemberConversation::class, AskTeammate::class, TeamSend::class, TeamRead::class, CreateUserPreference::class, ReadUserPreferences::class, UpdateUserPreference::class, DeleteUserPreference::class, WriteFile::class, EditFile::class, Bash::class];

    /** Tools for running the team. A new factory gives them to its lead only, and the operations refuse a member that calls them. */
    public const TEAM = ['list_team', 'add_team_member', 'message_team_member', 'update_team_member', 'remove_team_member', 'read_member_conversation'];

    /** Tools for working with teammates. A new factory gives them to its members only: the lead hands work over with its own tools. */
    public const MEMBER = ['ask_teammate'];

    /**
     * Tools that change code or run commands. No agent starts with them: a person switches each one on in Settings,
     * Tools, for the agent that should have it.
     */
    public const OPT_IN = ['write_file', 'edit_file', 'bash'];

    /** @return array<string, FactoryTool> keyed by name */
    public static function all(): array
    {
        $tools = [];
        foreach (self::TOOLS as $class) {
            $tools[$class::name()] = app($class);
        }

        return $tools;
    }

    public static function find(string $name): ?FactoryTool
    {
        return self::all()[$name] ?? null;
    }

    /** Make the database match the code. Built-in tools are approved because they ship with the platform. */
    public static function sync(): void
    {
        foreach (self::all() as $name => $tool) {
            $definition = ToolDefinition::query()->firstOrNew(['name' => $name, 'version' => $tool->version()]);
            $definition->setAttribute('contract', [
                'group' => $tool->group(),
                'description' => $tool->description(),
                'read_only' => $tool->readOnly(),
                'schema' => self::describe($tool),
                'params' => self::params($tool),
            ]);
            $definition->approved = true;
            $definition->save();
        }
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
