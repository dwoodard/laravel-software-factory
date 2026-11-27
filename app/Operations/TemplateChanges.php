<?php

namespace App\Operations;

use App\Models\Agent;
use App\Models\Conversation;
use App\Models\Decision;
use App\Models\FactoryInstance;
use App\Models\TemplateChange;
use App\Models\ToolDefinition;
use App\Models\WorkItem;
use App\Services\Notifier;
use App\Support\AgentPresets;
use App\Support\Blueprints;
use App\Tools\ToolRegistry;
use Illuminate\Support\Str;

/**
 * The template-change job: how a blueprint gains a capability that takes code, such as a new harness of tools.
 *
 *   draft -> build -> review -> land -> activate
 *
 * The keeper drafts the request in the meta-factory. The builder factory (a dev team on this server's own repository,
 * chosen by a person) builds it as a work item through its code-change pipeline. A person reviews and accepts the change,
 * and deploys it. The keeper lands it once its tools are on this server: a draft blueprint version with the tools on for
 * the agents named. A person activates that version. Agents never write code into a blueprint, and nothing lands without
 * a person at review and at activation.
 */
final class TemplateChanges
{
    private function __construct(private readonly FactoryInstance $meta) {}

    public static function for(FactoryInstance $factory): self
    {
        MetaFactory::for($factory);

        return new self($factory);
    }

    /** The factory that builds template changes, when a person chose one. */
    public function builder(): ?FactoryInstance
    {
        $id = data_get($this->meta->settings, 'builder_factory_id');

        return $id ? MetaFactory::for($this->meta)->factories()->whereKey((int) $id)->first() : null;
    }

    /** A person chooses the factory that builds template changes: one with a coding pipeline, which this meta-factory reaches. */
    public function builderSet(Actor $actor, ?FactoryInstance $builder): void
    {
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a person chooses the factory that builds template changes.');
        }
        if ($builder) {
            $builder = MetaFactory::for($this->meta)->factoryFind($builder->id);
            FactoryOperations::for($builder)->pipelineTeam();
        }

        $this->meta->update(['settings' => ['builder_factory_id' => $builder?->id] + (array) $this->meta->settings]);
        FactoryOperations::for($this->meta)->record($actor, 'meta.builder', $builder ? "Template changes are built by {$builder->name}" : 'No factory builds template changes now');
    }

    /**
     * Draft a template change: a work item in the builder factory that asks for the tools, and the job that follows it. An
     * agent's request also asks the builder's lead to draft the spec; a person approves that spec before anything is built.
     *
     * @param  list<string>  $tools  the names of the tools the change adds
     * @param  list<string>  $agents  the blueprint agents that get them ("Lead" or a member's name); all of them when empty
     */
    public function request(Actor $actor, string $key, string $title, string $goal, array $tools, array $agents = []): TemplateChange
    {
        $blueprint = Blueprints::find($key);
        $builder = $this->builder() ?? throw new OperationException('invalid', 'No factory builds template changes yet. A person chooses one in Settings, Blueprints.');
        $title = trim($title);
        $goal = trim($goal);
        if ($title === '' || $goal === '') {
            throw new OperationException('invalid', 'Give the change a title and a goal: what the agents can do with it.');
        }
        $tools = array_values(array_unique(array_map(fn ($t) => trim((string) $t), $tools)));
        if ($tools === [] || count($tools) > 12 || array_filter($tools, fn (string $t) => ! preg_match('/\A[a-z][a-z0-9_]{2,40}\z/', $t))) {
            throw new OperationException('invalid', 'Name 1 to 12 new tools in snake_case, such as save_note.');
        }
        if ($existing = array_intersect($tools, array_keys(ToolRegistry::all()))) {
            throw new OperationException('invalid', 'These tools exist already: '.implode(', ', $existing).'. Switch them on with change_blueprint; a template change is for tools that need code.');
        }
        $names = self::agentNames($blueprint->body);
        $agents = array_values(array_unique($agents)) ?: $names;
        if ($unknown = array_diff($agents, $names)) {
            throw new OperationException('invalid', 'Blueprint '.$blueprint->key.' has no agent '.implode(', ', $unknown).'. It has: '.implode(', ', $names).'.');
        }
        if (TemplateChange::query()->where('meta_factory_id', $this->meta->id)->where('blueprint_key', $key)->where('title', $title)->whereIn('status', TemplateChange::OPEN)->exists()) {
            throw new OperationException('invalid', "A template change \"{$title}\" for {$key} is already open.");
        }

        $item = FactoryOperations::for($builder)->workItemCreate($actor, ['title' => Str::limit("Template change: {$title}", 250, ''), 'description' => self::brief($blueprint->key, $title, $goal, $tools, $agents)]);
        $change = TemplateChange::query()->create([
            'meta_factory_id' => $this->meta->id, 'blueprint_key' => $key, 'title' => Str::limit($title, 250, ''), 'goal' => $goal, 'tools' => $tools, 'agents' => $agents,
            'builder_factory_id' => $builder->id, 'work_item_id' => $item->id, 'status' => 'requested', 'requested_by' => $actor->label(),
        ]);
        $change->logStep('draft', $actor->label(), "Work item {$item->id} in {$builder->name}");
        $actor->isAgent() && Mailbox::for($this->meta)->send($actor, $builder->id, "Draft the spec for work item {$item->id} with draft_spec, from its description. Do not start it: a person approves the spec first.");
        FactoryOperations::for($this->meta)->record($actor, 'template-change.requested', "Template change {$change->id} for {$key}: {$title} (work item {$item->id} in {$builder->name})", "template-change:{$change->id}");
        Notifier::notify($this->meta, 'blueprint', "Template change for {$key}: {$title}. Its spec waits for you in {$builder->name}, work item {$item->id}.");

        return $change;
    }

    /**
     * Bring a change up to date with its work item: built, waiting for review, accepted or rejected. The builder's change
     * set decision calls this, and so does every read, so a change never shows a step that already moved on.
     */
    public function sync(TemplateChange $change): TemplateChange
    {
        if (! in_array($change->status, ['requested', 'building', 'in_review'], true)) {
            return $change;
        }
        $item = $change->workItem;
        $status = match (true) {
            $item === null => 'abandoned',
            $item->outcome === 'accepted' => 'accepted',
            in_array($item->outcome, ['rejected', 'abandoned'], true) => 'rejected',
            $item->status === 'in_review' => 'in_review',
            $item->runs()->exists() => 'building',
            default => 'requested',
        };
        if ($status === $change->status) {
            return $change;
        }

        $change->update(['status' => $status]);
        match ($status) {
            'building' => $change->logStep('build', 'system', "Work item {$change->work_item_id} is running in the builder"),
            'in_review' => $change->logStep('review', 'system', 'The change waits for a person to review it'),
            'accepted' => $change->logStep('review', 'person', 'Accepted. Deploy it, then the keeper lands it'),
            'rejected' => $change->logStep('review', 'person', 'Rejected: '.($change->workItem()->value('outcome_reason') ?: 'no reason given')),
            default => $change->logStep('draft', 'system', 'The work item is gone'),
        };
        FactoryOperations::for($this->meta)->record(Actor::system(), "template-change.{$status}", "Template change {$change->id} ({$change->title}) is ".str_replace('_', ' ', $status), "template-change:{$change->id}");
        $status === 'accepted' && Notifier::notify($this->meta, 'blueprint', "Template change \"{$change->title}\" was accepted. Deploy it, then ask the keeper to land it in {$change->blueprint_key}.");

        return $change->refresh();
    }

    /** A person decided the change set of a work item. If it builds a template change, the change moves with it. */
    public static function workItemDecided(WorkItem $item): void
    {
        foreach (TemplateChange::query()->where('work_item_id', $item->id)->get() as $change) {
            $meta = FactoryInstance::query()->find($change->meta_factory_id);
            $meta?->isMeta() && self::for($meta)->sync($change);
        }
    }

    /**
     * Land an accepted change, through the human-near-the-loop gate: the first call asks the person "land it?" and stops;
     * the tool refuses while that question waits, and lands only on their yes. Landing drafts the next blueprint version
     * with the tools on for the agents the change names, once every tool is on this server. Any other answer leaves it
     * unlanded with the answer in its record, and the keeper asks again after changing what was asked.
     */
    public function land(Actor $actor, int $id, ?string $reason = null, ?Conversation $conversation = null): TemplateChange
    {
        $change = $this->sync($this->find($id));
        if ($change->status !== 'accepted') {
            throw new OperationException('invalid', "Template change {$change->id} is ".str_replace('_', ' ', $change->status).'. Only an accepted change lands.');
        }
        ToolRegistry::sync();
        $missing = array_diff($change->tools, ToolDefinition::query()->where('approved', true)->whereIn('name', $change->tools)->pluck('name')->all());
        if ($missing) {
            throw new OperationException('invalid', 'Not on this server yet: '.implode(', ', $missing).'. A person deploys the accepted change (factory pull, merge, deploy, restart Horizon), then land it.');
        }

        // The gate is code: no landing without a decision the person answered yes.
        $decision = $change->decision_id ? Decision::query()->find($change->decision_id) : null;
        if ($decision === null) {
            if (! $actor->isAgent()) {
                throw new OperationException('invalid', 'The keeper asks before it lands a change; a person answers that question.');
            }
            $question = "Approve CH-{$change->id}: land {$change->title} in {$change->blueprint_key}, on at the start for ".implode(', ', $change->agents ?? ['every agent']).'?';
            $decision = FactoryOperations::for($this->meta)->decisionAsk($actor, $question, ['Yes', 'No'], $conversation);
            $change->update(['decision_id' => $decision->id]);
            $change->logStep('ask', $actor->label(), 'Asked the person to approve landing it');
            FactoryOperations::for($this->meta)->record($actor, 'template-change.asked', "Template change {$change->id} waits for a person's yes to land", "template-change:{$change->id}");

            throw new ApprovalWaiting($decision->id, "Asked the person (question {$decision->id}) to approve landing CH-{$change->id}. It lands when they say yes: call land_capability again then.");
        }
        if ($decision->status === 'pending') {
            throw new OperationException('invalid', "CH-{$change->id} waits on the person's answer to question {$decision->id}. Do not land it before they say yes.");
        }
        if (! self::isYes($decision)) {
            $change->update(['decision_id' => null]);
            $change->logStep('ask', 'person', 'Not approved: '.($decision->answer ?? $decision->status));
            throw new OperationException('invalid', "The person did not approve landing CH-{$change->id}: ".($decision->answer ?? $decision->status).'. Change what they asked for, then ask again.');
        }

        $body = MetaFactory::for($this->meta)->newestBody($change->blueprint_key);
        $agents = $change->agents ?? self::agentNames($body);
        if (in_array('Lead', $agents, true)) {
            $body['lead_tools'] = array_values(array_unique([...($body['lead_tools'] ?? []), ...$change->tools]));
        }
        foreach ($body['members'] ?? [] as $i => $m) {
            if (in_array(self::memberName($m, $i), $agents, true)) {
                $body['members'][$i]['tools'] = array_values(array_unique([...($m['tools'] ?? []), ...$change->tools]));
            }
        }

        $blueprint = MetaFactory::for($this->meta)->blueprintChange($actor, $change->blueprint_key, $body, $reason ?: "Lands template change {$change->id}: {$change->title}", 'change', ['template_change' => $change->id, 'tools' => $change->tools, 'decision' => $decision->id]);
        $change->update(['status' => 'landed', 'blueprint_version' => $blueprint->version]);
        $change->logStep('land', $actor->label(), "Approved by the person (question {$decision->id}); drafted {$blueprint->ref()} with ".implode(', ', $change->tools));
        FactoryOperations::for($this->meta)->record($actor, 'template-change.landed', "Template change {$change->id} landed as {$blueprint->ref()}, waiting for a person to activate it", "template-change:{$change->id}");

        return $change->refresh();
    }

    private static function isYes(Decision $decision): bool
    {
        return $decision->status === 'answered' && strtolower(trim((string) $decision->answer)) === 'yes';
    }

    /** A person activated a blueprint version: the template changes that landed in it are done. */
    public function activated(Actor $actor, string $key, int $version): void
    {
        foreach (TemplateChange::query()->where('meta_factory_id', $this->meta->id)->where('blueprint_key', $key)->where('blueprint_version', $version)->where('status', 'landed')->get() as $change) {
            $change->update(['status' => 'activated']);
            $change->logStep('activate', $actor->label(), "{$key} v{$version} is active: every factory after it starts with ".implode(', ', $change->tools));
        }
    }

    /**
     * The keeper declines its own change before anything is built: its spec is not approved and nothing ran. The builder's
     * work item is dismissed with it, so nobody builds it. Once building starts, only a person stops it (abandon).
     */
    public function decline(Actor $actor, int $id, string $reason): TemplateChange
    {
        $change = $this->sync($this->find($id));
        if ($actor->isAgent() && trim($reason) === '') {
            throw new OperationException('invalid', 'Say in reason why it is declined.');
        }
        if ($change->status !== 'requested' || $change->workItem?->spec_status === 'ready') {
            throw new OperationException('invalid', "Template change {$change->id} is ".($change->status === 'requested' ? 'approved to build' : str_replace('_', ' ', $change->status)).'. Only a draft is declined; a person abandons a change once it is approved or building.');
        }

        $item = $change->workItem;
        $item && FactoryOperations::for($item->factoryInstance)->workItemDismiss($actor, $item);
        $change->update(['status' => 'declined']);
        $change->logStep('draft', $actor->label(), 'Declined: '.trim($reason));
        FactoryOperations::for($this->meta)->record($actor, 'template-change.declined', "Template change {$change->id} declined: ".Str::limit(trim($reason), 120), "template-change:{$change->id}");

        return $change->refresh();
    }

    /** A person stops a change that is not done. Its work item stays in the builder for the person to dismiss or keep. */
    public function abandon(Actor $actor, int $id, ?string $reason = null): TemplateChange
    {
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a person abandons a template change.');
        }
        $change = $this->find($id);
        if (! in_array($change->status, TemplateChange::OPEN, true)) {
            throw new OperationException('invalid', "Template change {$change->id} is {$change->status} already.");
        }
        $change->update(['status' => 'abandoned']);
        $change->logStep($this->currentStep($change), $actor->label(), 'Abandoned'.($reason ? ": {$reason}" : ''));
        FactoryOperations::for($this->meta)->record($actor, 'template-change.abandoned', "Template change {$change->id} abandoned", "template-change:{$change->id}");

        return $change;
    }

    public function find(int $id): TemplateChange
    {
        return TemplateChange::query()->where('meta_factory_id', $this->meta->id)->whereKey($id)->first()
            ?? throw new OperationException('not_found', 'No such template change. Call list_template_changes to see them.');
    }

    /**
     * Every template change, newest first, each brought up to date, with the step it is on.
     *
     * @return list<array<string, mixed>>
     */
    public function list(?string $key = null, int $limit = 30): array
    {
        $changes = TemplateChange::query()->with(['workItem:id,title,status,spec_status,outcome', 'builder:id,uuid,name'])->where('meta_factory_id', $this->meta->id)
            ->when($key, fn ($q) => $q->where('blueprint_key', $key))->latest('id')->limit($limit)->get();

        return array_values($changes->map(fn (TemplateChange $c) => $this->present($this->sync($c)))->all());
    }

    /** @return array<string, mixed> */
    public function present(TemplateChange $c): array
    {
        $item = $c->workItem;

        return [
            'id' => $c->id, 'blueprint' => $c->blueprint_key, 'title' => $c->title, 'goal' => $c->goal, 'tools' => $c->tools, 'agents' => $c->agents,
            'status' => $c->status, 'step' => $this->currentStep($c), 'stage' => $this->stage($c), 'waits_on_you' => $this->waitsOnYou($c),
            'decision' => $c->decision_id && ($d = Decision::query()->with('agent:id,name')->find($c->decision_id)) ? ['id' => $d->id, 'status' => $d->status, 'question' => $d->question, 'options' => $d->options ?? [],
                'answer' => $d->answer, 'assumed' => $d->assumed, 'asked_by' => $d->agent?->name, 'created_at' => $d->created_at?->toIso8601String()] : null,
            'blueprint_version' => $c->blueprint_version, 'requested_by' => $c->requested_by,
            'builder' => $c->builder ? ['name' => $c->builder->name, 'uuid' => $c->builder->uuid] : null,
            'work_item' => $item ? ['id' => $item->id, 'title' => $item->title, 'status' => $item->status, 'spec_status' => $item->spec_status, 'outcome' => $item->outcome] : null,
            'next' => match ($c->status) {
                'requested' => $item?->spec_status === 'ready' ? 'A person runs the work item in the builder.' : 'A person approves the spec in the builder, then runs it.',
                'building' => 'The builder is working on it.',
                'in_review' => 'A person reviews the change in the builder.',
                'accepted' => $c->decision_id ? 'The keeper lands it once you answer yes.' : 'A person deploys it, then the keeper asks you to approve landing it.',
                'landed' => "A person activates {$c->blueprint_key} v{$c->blueprint_version}.",
                default => null,
            },
            'steps' => $c->steps ?? [], 'at' => $c->created_at?->toIso8601String(),
        ];
    }

    /** The human-near-the-loop stages: detected, drafted, built, asked, approved, promoted. */
    public const STAGES = ['detected', 'drafted', 'built', 'asked', 'approved', 'promoted'];

    private function stage(TemplateChange $c): string
    {
        $decision = $c->decision_id ? Decision::query()->find($c->decision_id) : null;

        return match (true) {
            $c->status === 'activated' => 'promoted',
            $c->status === 'landed', $decision && self::isYes($decision) => 'approved',
            $decision !== null && $decision->status === 'pending' => 'asked',
            in_array($c->status, ['in_review', 'accepted'], true) => 'built',
            $c->status === 'building', $c->workItem?->spec_status === 'ready' => 'drafted',
            default => 'detected',
        };
    }

    /** True when the next move is the person's: a spec to approve, a change to review, the land question, a version to activate. */
    private function waitsOnYou(TemplateChange $c): bool
    {
        return match ($c->status) {
            'requested' => $c->workItem !== null && in_array($c->workItem->spec_status, ['draft', 'ready'], true),
            'in_review', 'landed' => true,
            'accepted' => $c->decision_id !== null && Decision::query()->whereKey($c->decision_id)->where('status', 'pending')->exists(),
            default => false,
        };
    }

    private function currentStep(TemplateChange $c): string
    {
        return match ($c->status) {
            'requested' => 'draft',
            'building' => 'build',
            'in_review', 'rejected' => 'review',
            'accepted' => $c->decision_id ? 'ask' : 'review',
            'landed' => 'land',
            'activated' => 'activate',
            default => (string) (collect($c->steps ?? [])->last()['step'] ?? 'draft'),
        };
    }

    /**
     * @param  array<string, mixed>  $body
     * @return list<string> the agents of a blueprint by name: "Lead", then each member
     */
    public static function agentNames(array $body): array
    {
        $names = ['Lead'];
        foreach (array_values((array) ($body['members'] ?? [])) as $i => $m) {
            $names[] = self::memberName((array) $m, $i);
        }

        return $names;
    }

    /** @param  array<string, mixed>  $member */
    private static function memberName(array $member, int $i): string
    {
        return (string) ($member['name'] ?? (isset($member['preset']) ? AgentPresets::all()[$member['preset']]['agent'] : 'Member '.($i + 1)));
    }

    /**
     * What the builder is asked to build, in the shape every job hands an agent: its purpose, the variables it works
     * with, and the request in the requester's words. Its lead drafts the spec from this.
     *
     * @param  list<string>  $tools
     * @param  list<string>  $agents
     */
    private static function brief(string $key, string $title, string $goal, array $tools, array $agents): string
    {
        return "PURPOSE\nAdd one capability to this platform for blueprint {$key}, in code: {$title}. Once it is accepted and deployed, the meta-factory lands it in the blueprint, and every factory spun up from it after that starts with it.\n\n"
            ."VARIABLES\n- BLUEPRINT: {$key}\n- TOOLS: ".implode(', ', $tools)."\n- AGENTS: ".implode(', ', $agents)." (they get the tools when it lands)\n- AT_THE_START: on. A factory spun up from the blueprint has the tools on with no further step.\n\n"
            ."REQUEST\n{$goal}\n\n"
            ."HOW IT IS BUILT HERE\nFollow AGENTS.md: each tool in app/Tools/Platform and listed in ToolRegistry, every write through FactoryOperations with an Actor and a FactoryEvent, a MessagePresenter line for each tool, any new table in FactoryInstance::purge, and Pest tests including a refusal. Do not switch the tools on for anyone: landing them in the blueprint does that.";
    }
}
