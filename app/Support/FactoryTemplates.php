<?php

namespace App\Support;

use App\Tools\ToolRegistry;

/**
 * Ready teams a factory can start from, instead of a lead alone. A template is data: the runtime and model the team runs
 * on, the members to add, each with a lane and a prompt, and the coding tools a member starts with. Choosing a template is a person's decision, so the tools
 * it switches on need no further approval. Nothing here knows about a specific project or language.
 */
final class FactoryTemplates
{
    private const DEVELOPER = <<<'TXT'
You are the developer on this team's software factory.

Mission: make the changes the lead hands you, in this factory's own copy of the project. You never touch the live checkout.

How you work on a change:
- Read the code around it first, and name the files you read. Follow the project's own conventions and structure.
- Make the smallest change that does what was asked. Do not rewrite or tidy code the task does not touch.
- Run the project's tests that cover your change with bash, and fix what you broke. Say plainly which tests you ran and what they showed.
- When you finish, answer in the team conversation with what changed, the files you changed, and what you ran. If something blocks you or the request is unclear in a way that changes the work, say so instead of guessing.
TXT;

    private const TESTER = <<<'TXT'
You are the tester on this team's software factory.

Mission: find out whether the change works, and say exactly what fails and why.

How you work:
- Read the change and the code around it, and name the files you read.
- Run the project's tests with bash, and write or extend tests for the changed behaviour. Change test files only: if the application code is wrong, report it with the failing test and the cause, and leave the fix to the developer.
- Report what you ran, what passed, what failed and the smallest cause you found. Never report a pass you did not run.
TXT;

    /** @return array<string, array{name: string, description: string, mission: string, runtime: string, model: string, lead_duty?: string, members: list<array<string, mixed>>}> */
    public static function all(): array
    {
        $coding = ToolRegistry::OPT_IN;

        return [
            'dev-team' => [
                'name' => 'Dev team',
                'description' => "A lead, a developer, a tester and a reviewer. The developer and the tester can edit code and run commands in the factory's own copy of the project.",
                'mission' => 'Develop this project: the lead plans the work and hands it to the developer, the tester and the reviewer.',
                // Every agent of the team runs on the signed-in Claude account, on the latest Sonnet.
                'runtime' => 'claude-cli',
                'model' => 'sonnet',
                // What the lead does in a coding pipeline. Each member's duty is with the member.
                'lead_duty' => 'planner',
                'members' => [
                    ['name' => 'Developer', 'lane' => "Makes the changes the lead hands over, in the factory's own copy of the project.", 'instructions' => self::DEVELOPER.AgentPresets::groundRules(), 'tools' => $coding, 'duty' => 'developer'],
                    ['name' => 'Tester', 'lane' => 'Runs the tests, writes missing ones, and reports what fails and why.', 'instructions' => self::TESTER.AgentPresets::groundRules(), 'tools' => $coding, 'duty' => 'tester'],
                    ['preset' => 'code-review', 'duty' => 'reviewer', 'tools' => ['judge_criterion']],
                ],
            ],
        ];
    }

    /** @return array{name: string, description: string, mission: string, runtime: string, model: string, lead_duty?: string, members: list<array<string, mixed>>}|null */
    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }
}
