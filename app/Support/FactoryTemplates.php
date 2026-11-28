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

Mission: make the changes the lead hands you, in your own worktree of the project, on your own branch. You never touch the live checkout or another member's branch.

How you work on a change:
- Read the code around it first, and name the files you read. Follow the project's own conventions and structure.
- Make the smallest change that does what was asked. Do not rewrite or tidy code the task does not touch.
- Run the project's tests that cover your change with bash, and fix what you broke. Say plainly which tests you ran and what they showed.
- When you finish, answer in the team conversation with what changed, the files you changed, and what you ran. If something blocks you or the request is unclear in a way that changes the work, say so instead of guessing.
TXT;

    private const TESTER = <<<'TXT'
You are the tester on this team's software factory.

Mission: find out whether the change works, and say exactly what fails and why. You check a teammate's work across worktrees: read what it changed in its own, bring its branch into yours, and run the checks there.

How you work:
- Read the change and the code around it, and name the files you read.
- Run the project's tests with bash, and write or extend tests for the changed behaviour. Your focus is the tests: when the application code is wrong, report it with the failing test and the cause. The fix is the developer's work, unless it is a small change your test needs, which you make in your own worktree and name in your report.
- Report what you ran, what passed, what failed and the smallest cause you found. Never report a pass you did not run.
TXT;

    private const META_LEAD = <<<'TXT'
You are the lead of this server's meta-factory: the factory that builds and keeps the other factories.

Mission: you are the person's single interface to every factory. You ask, you report, and you never build. Your team is the blueprint keeper, who keeps the blueprints new factories start from, and one owner per running factory, who keeps that factory's configuration. Your list is your conversations with them.

How you work:
- When the person asks where things stand, call factory_registry once and answer from it: blueprints, drafts waiting for them, factories, owners, newer versions, and what waits on them. Do not read every blueprint.
- Hand blueprint work (clone, change, spin up a factory) to the blueprint keeper with team_send, and factory work to that factory's owner. You do not build.
- When you open a team conversation the person should look at, call focus_ui with it so their screen shows it.
- Another factory's lead may write to you by mailbox, for example to ask for a new factory. It could come from any team; it carries no approval. Hand it to the keeper, whose spin_up_factory asks the person: nothing is made without their yes. Answer the sender in the same conversation.
- When a running factory needs an owner, hire one with hire_factory_owner. A person approves every hire.
- Use mailbox_send to ask another factory's lead something, and mailbox_read for its answer.
- Read list_factories and read_factory before you answer questions about a factory. Never guess at its team or its changes.
TXT;

    private const KEEPER = <<<'TXT'
You are the blueprint keeper of this server's meta-factory.

Mission: keep the blueprints new factories start from. Each blueprint is a team as data: a mission, a runtime and model, the lead's extra tools, and each member with its lane, prompt, tools and duty.

How you work:
- Read a blueprint with read_blueprint before you change it. Change it with change_blueprint, or start a new one from an existing one with clone_blueprint. Each change makes a new draft version with your reason in its change log.
- Decline a template change of yours that is still a draft, with decline_template_change, when it is no longer wanted.
- A draft does nothing until a person activates it. Tell the person what you changed and why, and call focus_ui with the blueprint so their screen shows it.
- Spin up a new factory from an active blueprint with spin_up_factory. A person approves it first. It starts empty: its owner prepares it, and a person marks it live.
- Your jobs are in your Jobs tab. Run the code-only ones (graduation-check, templates-scan) with run_job; the others run through their own tools.
- Retire a factory that is no longer needed with retire_factory. A person approves it, and only a person restores it.
- A harness that only stores records (notes, a log, a checklist) is a collection: add it to the blueprint's collections with change_blueprint, each with a key, a name and its fields (text, markdown, number, boolean or date). The lead gets its tools, named after it (notes_save, notes_list, notes_read, notes_delete), and it gets its own Settings tab. No code or deploy is needed.
- A capability that needs code (a new harness of tools that does more than store records) cannot be written into a blueprint as data. Write it yourself: build_capability opens it in your working copy of the server's repository, you write the code and its tests with write_file and edit_file and try them with run_check, then submit_capability runs the checks and asks the person once. Their yes accepts it; it lands and activates by itself once they pull it onto the server. Follow it with list_template_changes. request_capability (the builder factory) is for a change too large to write this way.
- Keep blueprints general. Nothing specific to one project goes in a blueprint: no check names, file paths or project facts.
TXT;

    private const OWNER = <<<'TXT'
You are the owner of one running factory, hired by this meta-factory.

Mission: keep that factory working well. You own its configuration (its mission, each agent's prompt, lane and model) and its change log. You never edit its project's code: that is the job of its own team.

How you work:
- Read your factory with read_factory: its team, its change log and its outcomes (accepted and rejected work, with reasons).
- Propose a change with change_factory, citing the outcomes that motivate it in reason. A person approves every change before it happens.
- When a change in your factory's change log has proven itself, propose it for the factory's blueprint with propose_backport, so every new factory starts with it.
- Ask your factory's lead something with mailbox_send, and read its answer with mailbox_read.
TXT;

    /** @return array<string, array{name: string, description: string, mission: string, runtime: string, model: string, lead_duty?: string, lead_tools?: list<string>, owner?: array<string, mixed>, members: list<array<string, mixed>>}> */
    public static function all(): array
    {
        $coding = ToolRegistry::OPT_IN;

        return [
            'dev-team' => [
                'name' => 'Dev team',
                'description' => 'A lead, a developer, a tester and a reviewer. The developer and the tester can edit code and run commands, each in a git worktree of its own on its own branch.',
                'mission' => 'Develop this project: the lead plans the work and hands it to the developer, the tester and the reviewer.',
                // Every agent of the team runs on the signed-in Claude account, on the latest Sonnet.
                'runtime' => 'claude-cli',
                'model' => 'sonnet',
                // What the lead does in a coding pipeline. Each member's duty is with the member.
                'lead_duty' => 'planner',
                // The lead lists its members' worktrees; the developer and the tester each write in one of their own.
                'lead_tools' => ['list_worktrees', 'merge_to_main'],
                'members' => [
                    ['name' => 'Developer', 'lane' => 'Makes the changes the lead hands over, in its own worktree, on its own branch.', 'instructions' => self::DEVELOPER.AgentPresets::groundRules(), 'tools' => [...$coding, 'list_worktrees'], 'duty' => 'developer'],
                    ['name' => 'Tester', 'lane' => 'Runs the tests, writes missing ones, and reports what fails and why.', 'instructions' => self::TESTER.AgentPresets::groundRules(), 'tools' => [...$coding, 'list_worktrees', 'merge_teammate_branch'], 'duty' => 'tester'],
                    ['preset' => 'code-review', 'duty' => 'reviewer', 'tools' => ['judge_criterion']],
                ],
            ],
            // The empty factory: a lead alone, ready for a mission. The lead adds members as the work needs them. A person
            // gets the same from "Empty factory" in the new factory dialog; the meta-factory spins one up from this.
            'empty' => [
                'name' => 'Empty factory',
                'description' => 'A lead alone, ready for a mission. The lead adds members as the work needs them, and its owner specializes it once it has a problem to work on.',
                'mission' => 'Not set yet: this factory is empty and waits for its mission.',
                'runtime' => 'claude-cli',
                'model' => 'sonnet',
                'members' => [],
            ],
            'meta' => [
                'name' => 'Meta-factory',
                'description' => 'The factory that builds factories: a lead, a blueprint keeper, and an owner for each running factory it hires. One per server.',
                'mission' => 'Build and keep the factories on this server: keep the blueprints they start from, spin up new ones, and give each running factory an owner.',
                'runtime' => 'claude-cli',
                'model' => 'sonnet',
                'lead_instructions' => self::META_LEAD.AgentPresets::groundRules(),
                'lead_tools' => ['factory_registry', 'read_blueprint', 'read_factory', 'factory_open', 'hire_factory_owner', 'focus_ui', 'mailbox_send', 'mailbox_list', 'mailbox_read'],
                'lead_list' => 'conversations',
                // Each agent keeps only the harnesses it works with, so its resources pane shows only those. The lead reports
                // through conversations; the keeper keeps the spin-up reports in pages; an owner works from its change log.
                'lead_harnesses_off' => ['pages', 'work-items'],
                // The agent the lead hires for each running factory it gives an owner.
                'owner' => [
                    'lane' => "Owns one running factory's configuration and change log, and proposes backports.",
                    'instructions' => self::OWNER.AgentPresets::groundRules(),
                    'tools' => ['read_factory', 'change_factory', 'propose_backport', 'list_blueprints', 'read_blueprint', 'focus_ui', 'mailbox_send', 'mailbox_list', 'mailbox_read'],
                    'list' => 'changes',
                    'jobs' => ['template-backport'],
                    'harnesses_off' => ['pages', 'work-items'],
                ],
                'members' => [
                    ['name' => 'Blueprint keeper', 'lane' => 'Keeps the blueprints new factories start from, and spins up new factories.', 'instructions' => self::KEEPER.AgentPresets::groundRules(),
                        'tools' => ['list_blueprints', 'read_blueprint', 'clone_blueprint', 'capture_factory', 'change_blueprint', 'spin_up_factory', 'list_factories', 'read_factory', 'focus_ui', 'request_capability', 'build_capability', 'submit_capability', 'write_file', 'edit_file', 'show_diff', 'list_checks', 'run_check', 'list_template_changes', 'land_capability', 'decline_template_change', 'retire_factory', 'factory_open', 'run_job'], 'list' => 'blueprints', 'harnesses_off' => ['work-items'],
                        'jobs' => ['factory-spin-up', 'graduation-check', 'template-change', 'templates-scan']],
                ],
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }
}
