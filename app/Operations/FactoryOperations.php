<?php

namespace App\Operations;

use App\FactoryJobs\JobCatalog;
use App\Jobs\ContinuePipelineRun;
use App\Jobs\ReplyToConversation;
use App\Jobs\RunSubagent;
use App\Jobs\TellApprovalAsker;
use App\Jobs\TellDecisionAsker;
use App\Models\Agent;
use App\Models\ApprovalRequest;
use App\Models\ChangeSet;
use App\Models\Conversation;
use App\Models\Criterion;
use App\Models\CronJob;
use App\Models\Decision;
use App\Models\FactoryBlueprint;
use App\Models\FactoryChange;
use App\Models\FactoryEvent;
use App\Models\FactoryInstance;
use App\Models\Page;
use App\Models\Preference;
use App\Models\SpecFeedback;
use App\Models\StepRun;
use App\Models\SubagentRun;
use App\Models\ToolCall;
use App\Models\ToolDefinition;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Models\WorkItem;
use App\Services\Activity;
use App\Services\Compaction;
use App\Services\CronRunner;
use App\Services\ModelCatalog;
use App\Services\Notifier;
use App\Support\AgentPresets;
use App\Support\Blueprints;
use App\Support\CommandExplainer;
use App\Tools\ToolContext;
use App\Tools\ToolRegistry;
use App\Workspaces\GitHub;
use App\Workspaces\PullRequests;
use App\Workspaces\WorkingCopy;
use App\Workspaces\Worktrees;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Models\Conversation as SdkConversation;

/**
 * The shared operations layer for one factory. The browser controllers (people) and the agent tools call
 * exactly these methods, so every rule, approval and audit entry lives in one place.
 *
 * Operations never trust the caller to scope them: they only reach records of this factory.
 */
final class FactoryOperations
{
    public const APPROVAL_TTL_HOURS = 24;

    /** The run whose own working copy the coding operations use. Without one they use the factory's copy. */
    private ?WorkflowRun $run = null;

    /** The agent whose own copy the coding operations use outside a run, when it has the Worktrees harness. */
    private ?Agent $agent = null;

    private function __construct(private readonly FactoryInstance $factory) {}

    /** The same operations, working in this run's own copy of the code. */
    public function inRun(?WorkflowRun $run): self
    {
        $ops = new self($this->factory);
        $ops->run = $run;
        $ops->agent = $this->agent;

        return $ops;
    }

    /** The operations a tool call uses: in its run's copy when it is part of a run, else in its agent's own when it has one. */
    public static function forContext(ToolContext $context): self
    {
        $ops = self::for($context->factory)->inRun($context->stepRun?->workflowRun);
        $ops->agent = $context->agent;

        return $ops;
    }

    private function copy(): WorkingCopy
    {
        return $this->run ? WorkingCopy::forRun($this->run) : WorkingCopy::forContext($this->factory, null, $this->agent);
    }

    public static function for(FactoryInstance $factory): self
    {
        return new self($factory);
    }

    /** @param  array<string, mixed>  $payload */
    public function record(Actor $actor, string $kind, string $summary, ?string $subject = null, array $payload = []): void
    {
        Activity::record($this->factory, $kind, $summary, $actor->user, $subject, $payload, $actor->label());
    }

    // --- approvals -----------------------------------------------------------------------------------------

    /**
     * Agents need a person's approval, bound to this exact action (the key). An approval is used once and expires.
     * People are never asked.
     *
     * @throws ApprovalRequired
     */
    /**
     * @param  list<string>  $items  exactly what the action touches, one line each, shown on the approval so the person
     *                               decides on the things themselves and not on a count
     */
    public function requireApproval(Actor $actor, string $key, string $summary, array $items = []): void
    {
        if (! $actor->isAgent()) {
            return;
        }

        $open = fn () => ApprovalRequest::query()->where('factory_id', $this->factory->id)->where('key', $key)->where('expires_at', '>', now());

        $approved = $open()->where('status', 'approved')->orderBy('id')->first();
        if ($approved && ApprovalRequest::query()->whereKey($approved->id)->where('status', 'approved')->update(['status' => 'consumed']) === 1) {
            $this->record($actor, 'approval.consumed', "Used approval {$approved->id}: {$summary}");

            return;
        }

        $pending = $open()->where('status', 'pending')->first();
        if ($pending) {
            throw new ApprovalRequired($pending->id, $summary);
        }

        $request = ApprovalRequest::query()->create([
            // The summary is a label that fits its column. What the agent asked for in full is kept with the request.
            'factory_id' => $this->factory->id, 'key' => $key, 'summary' => Str::limit($summary, 254, '…'), 'status' => 'pending',
            'expires_at' => now()->addHours(self::APPROVAL_TTL_HOURS), 'requested_action' => $items === [] ? null : ['items' => $items],
        ]);
        $this->record($actor, 'approval.requested', $summary);

        throw new ApprovalRequired($request->id, $summary);
    }

    /** Only a person decides. A pending, unexpired request can be decided once. */
    public function decideApproval(Actor $actor, ApprovalRequest $approval, bool $approve): void
    {
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a person can decide an approval.');
        }

        $status = $approve ? 'approved' : 'denied';
        $claimed = ApprovalRequest::query()->whereKey($approval->id)->where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->update(['status' => $status, 'decided_by_user_id' => $actor->user?->id, 'decided_at' => now()]);

        if ($claimed !== 1) {
            throw new OperationException('invalid', 'This request was already decided or has expired.');
        }

        $this->record($actor, 'approval.decided', "Approval {$approval->id} {$status}");
        if (! $this->tellAsker($actor, $approval->refresh(), $approve) && $actor->user) {
            TellApprovalAsker::dispatch($approval->id, $actor->user->id, $approve)->delay(15);
        }
    }

    /**
     * An approval lets the agent do the thing. It does not do it: the agent has to make the call again. So the
     * conversation that asked is told the decision, in the name of the person who made it, and the agent carries on
     * by itself. When that conversation is gone, nothing is sent. When it is still answering, nothing is sent yet and
     * this returns false, so the caller can try again once the answer has ended.
     */
    public function tellAsker(Actor $actor, ApprovalRequest $approval, bool $approved): bool
    {
        /** @var array<string, mixed> $asked */
        $asked = (array) $approval->requested_action;
        $conversation = isset($asked['conversation']) ? $this->factory->conversations()->whereKey((string) $asked['conversation'])->first() : null;
        if (! $conversation || ! $actor->user) {
            return true;
        }

        $what = isset($asked['tool']) ? " ({$asked['tool']} with the same arguments)" : '';
        try {
            $this->conversationSend($actor, $conversation, $approved
                ? "[Automatic message: I approved request {$approval->id}: {$approval->summary}. Make the same tool call again now{$what}, then tell me what changed.]"
                : "[Automatic message: I denied request {$approval->id}: {$approval->summary}. Do not ask for it again unless I say so.]");
        } catch (OperationException) {
            // The agent is still answering, most often the very answer it asked in.
            return false;
        }

        return true;
    }

    // --- decisions -----------------------------------------------------------------------------------------

    /**
     * An agent asks a person a question, with the choices it can see. It never waits: the answer comes back to the
     * conversation that asked, as a message. An agent can only have so many questions waiting at once.
     *
     * @param  list<string>  $options
     */
    public function decisionAsk(Actor $actor, string $question, array $options = [], ?Conversation $conversation = null, ?WorkflowRun $run = null, ?string $assumed = null): Decision
    {
        $agent = $actor->agent ?? throw new OperationException('denied', 'Only an agent asks a person a question.');
        $this->ownAgent($agent);

        $question = trim($question);
        if ($question === '') {
            throw new OperationException('invalid', 'Say what you are asking.');
        }

        $max = max(1, (int) config('factory.decisions.max_pending_per_agent'));
        if ($this->factory->decisions()->where('agent_id', $agent->id)->where('status', 'pending')->count() >= $max) {
            throw new OperationException('denied', "You already have {$max} questions waiting for the person. Wait for their answers before you ask another.");
        }

        $options = array_values(array_unique(array_filter(array_map(fn (mixed $o): string => trim((string) $o), $options), fn (string $o): bool => $o !== '')));
        $assumed = trim((string) $assumed) ?: null;
        if ($assumed !== null && $options !== [] && ! in_array($assumed, $options, true)) {
            throw new OperationException('invalid', 'Assume one of the options you offer: '.implode(', ', $options).'.');
        }

        $decision = $this->factory->decisions()->create([
            'agent_id' => $agent->id, 'conversation_id' => $conversation?->id, 'workflow_run_id' => $run?->id, 'question' => $question, 'options' => $options ?: null,
            'assumed' => $assumed !== null ? Str::limit($assumed, 299, '') : null,
        ]);
        $going = $assumed !== null ? ' Going ahead with "'.Str::limit($assumed, 80).'" until you answer.' : '';
        $this->record($actor, 'decision.asked', "{$agent->name} asks: ".Str::limit($question, 100).$going, "decision:{$decision->id}");
        Notifier::notify($this->factory, 'decision', "{$agent->name} asks: ".Str::limit($question, 200).$going);

        return $decision;
    }

    /** A person answers a question, with one of its options or in their own words. A question is answered once. */
    public function decisionAnswer(Actor $actor, Decision $decision, string $answer): void
    {
        $this->ownDecision($decision);
        $user = $actor->user;
        if (! $actor->isHuman() || ! $user) {
            throw new OperationException('denied', 'Only a person answers a question.');
        }

        $answer = trim($answer);
        if ($answer === '') {
            throw new OperationException('invalid', 'Pick an option or write an answer.');
        }
        if (mb_strlen($answer) > 2000) {
            throw new OperationException('invalid', 'An answer is at most 2000 characters.');
        }

        $this->settleDecision($actor, $decision, ['status' => 'answered', 'answer' => $answer, 'answered_by_user_id' => $user->id, 'answered_at' => now()], 'answered');
    }

    /**
     * A person who is not ready to decide asks the agent to explain first: what each option would do, with an example.
     * The question stays open on its card, so the person answers it once they understand it. Their own words about what
     * is unclear go with it.
     */
    public function decisionExplain(Actor $actor, Decision $decision, ?string $about = null): void
    {
        $this->ownDecision($decision);
        if (! $actor->isHuman() || ! $actor->user) {
            throw new OperationException('denied', 'Only a person asks for a question to be explained.');
        }
        if ($decision->status !== 'pending') {
            throw new OperationException('invalid', 'This question was already answered or dismissed.');
        }
        $about = trim((string) $about);
        if (mb_strlen($about) > 2000) {
            throw new OperationException('invalid', 'Say what is unclear in at most 2000 characters.');
        }
        $conversation = $decision->conversation_id ? $this->factory->conversations()->whereKey($decision->conversation_id)->first() : null;
        if (! $conversation) {
            throw new OperationException('invalid', 'This question did not come from a conversation, so there is no one to explain it. Answer it, or dismiss it and ask in a conversation.');
        }

        $asked = Str::limit($decision->question, 160);
        $options = $decision->options ? ' The options: '.implode(' / ', $decision->options).'.' : '';
        $this->conversationSend($actor, $conversation, "[Automatic message: Before I answer your question {$decision->id} (\"{$asked}\"), I need to understand it.".($about !== '' ? " {$about}" : '').$options
            .' Explain in plain words what each choice would do, with a short example of what happens after it, and which you would pick and why. Do not act on any choice yet. The question stays open, and I will answer it on its card.]');
        $this->record($actor, 'decision.explain', "Asked for question {$decision->id} to be explained first", "decision:{$decision->id}");
    }

    /** A person sets a question aside. The agent is told, and does not ask it again unless the person says so. */
    public function decisionDismiss(Actor $actor, Decision $decision): void
    {
        $this->ownDecision($decision);
        $user = $actor->user;
        if (! $actor->isHuman() || ! $user) {
            throw new OperationException('denied', 'Only a person dismisses a question.');
        }

        $this->settleDecision($actor, $decision, ['status' => 'dismissed', 'answered_by_user_id' => $user->id, 'answered_at' => now()], 'dismissed');
    }

    /** @param  array<string, mixed>  $values */
    private function settleDecision(Actor $actor, Decision $decision, array $values, string $status): void
    {
        $claimed = Decision::query()->whereKey($decision->id)->where('status', 'pending')->update($values);
        if ($claimed !== 1) {
            throw new OperationException('invalid', 'This question was already answered or dismissed.');
        }

        $this->record($actor, "decision.{$status}", "Question {$decision->id} {$status}", "decision:{$decision->id}");
        $this->clearNeedsPerson($decision->agent_id);
        if (! $this->tellDecisionAsker($actor, $decision->refresh()) && $actor->user) {
            TellDecisionAsker::dispatch($decision->id, $actor->user->id)->delay(15);
        }
        $decision->workflow_run_id && $this->resumeWaitingRun((int) $decision->workflow_run_id);
    }

    /**
     * A run waiting on the person goes on once none of its questions is still pending: its plan step runs again with the
     * answers. A question that carries an assumption never held the run, so it is not waited for.
     */
    private function resumeWaitingRun(int $runId): void
    {
        if (Decision::query()->where('workflow_run_id', $runId)->where('status', 'pending')->whereNull('assumed')->exists()) {
            return;
        }
        $claimed = WorkflowRun::query()->whereKey($runId)->where('status', 'waiting')->update(['status' => 'running']);
        if ($claimed === 1) {
            StepRun::query()->where('workflow_run_id', $runId)->where('status', 'waiting')->update(['status' => 'pending']);
            ContinuePipelineRun::dispatch($runId);
        }
    }

    /**
     * The conversation that asked is told the person's reply, in their name, and the agent carries on by itself. When that
     * conversation is gone, nothing is sent. When it is still answering, nothing is sent yet and this returns false, so the
     * caller can try again once the answer has ended.
     */
    public function tellDecisionAsker(Actor $actor, Decision $decision): bool
    {
        $conversation = $decision->conversation_id ? $this->factory->conversations()->whereKey($decision->conversation_id)->first() : null;
        if (! $conversation || ! $actor->user || $decision->status === 'pending') {
            return true;
        }

        $asked = Str::limit($decision->question, 160);
        try {
            $this->conversationSend($actor, $conversation, match (true) {
                $decision->status !== 'answered' => "[Automatic message: I dismissed your question {$decision->id} (\"{$asked}\") for now. Do not ask it again unless I say so.]",
                $decision->assumed !== null && $decision->answer !== $decision->assumed => "[Automatic message: I answered your question {$decision->id} (\"{$asked}\"): {$decision->answer}. You went ahead with \"{$decision->assumed}\": change what you did to match my answer, then tell me what changed.]",
                $decision->assumed !== null => "[Automatic message: I answered your question {$decision->id} (\"{$asked}\"): {$decision->answer}, as you assumed. Nothing to change.]",
                default => "[Automatic message: I answered your question {$decision->id} (\"{$asked}\"): {$decision->answer}. Carry on with that, then tell me what changed.]",
            });
        } catch (OperationException) {
            // The agent is still answering, most often the very answer it asked in.
            return false;
        }

        return true;
    }

    /**
     * The human-near-the-loop gate, in code: an agent's action that needs the person's yes asks them a Decision for you
     * (Yes, No, Other) the first time and stops; it is refused while the question waits; on a yes it goes ahead once, in the
     * name of the person who said yes. Any other answer refuses it and lets the agent ask again. A person acting directly is
     * their own yes. Returns the person the action is done for.
     *
     * @throws ApprovalWaiting when the question was just asked
     */
    public function requireDecision(Actor $actor, string $key, string $question, ?Conversation $conversation = null): User
    {
        if ($actor->isHuman() && $actor->user) {
            return $actor->user;
        }
        $agent = $actor->agent ?? throw new OperationException('denied', 'Only a person or an agent does this.');
        $key = Str::limit($key, 190, '');
        $decision = $this->factory->decisions()->where('action_key', $key)->latest('id')->first();

        if ($decision === null) {
            $decision = $this->decisionAsk($actor, $question, ['Yes', 'No'], $conversation);
            $decision->update(['action_key' => $key]);

            throw new ApprovalWaiting($decision->id, "Asked the person (question {$decision->id}): {$question} Wait for their answer: it arrives as a message. On a yes, make the same call again.");
        }
        if ($decision->status === 'pending') {
            throw new OperationException('invalid', "This waits on the person's answer to question {$decision->id}. Do not do it before they say yes.");
        }

        // A yes is used once; any answer frees the key, so a later call asks again.
        Decision::query()->whereKey($decision->id)->update(['action_key' => null]);
        if ($decision->status !== 'answered' || strtolower(trim((string) $decision->answer)) !== 'yes') {
            throw new OperationException('invalid', "The person did not approve it (question {$decision->id}): ".($decision->answer ?? $decision->status).'. Change what they asked for before you ask again.');
        }
        $this->record($actor, 'decision.used', "{$agent->name} went ahead on the person's yes to question {$decision->id}", "decision:{$decision->id}");

        return User::query()->whereKey($decision->answered_by_user_id)->first() ?? throw new OperationException('invalid', 'The person who said yes is gone, so there is nobody to do it for.');
    }

    /**
     * An agent takes back its own question or approval request once it no longer applies, so the person is not asked about
     * something that is moot. Only the agent that asked, and only while nothing was decided. A run that waited on the
     * question goes on.
     *
     * @return array{withdrawn: string}
     */
    public function withdraw(Actor $actor, ?int $decisionId, ?int $approvalId, string $reason): array
    {
        $agent = $actor->agent ?? throw new OperationException('denied', 'Only an agent withdraws what it asked. A person dismisses or denies it.');
        $this->ownAgent($agent);
        $reason = trim($reason);
        if ($reason === '') {
            throw new OperationException('invalid', 'Say in reason why it no longer applies.');
        }
        if (($decisionId === null) === ($approvalId === null)) {
            throw new OperationException('invalid', 'Name one thing to withdraw: question_id or approval_id.');
        }

        if ($decisionId !== null) {
            $decision = $this->factory->decisions()->whereKey($decisionId)->where('agent_id', $agent->id)->first()
                ?? throw new OperationException('not_found', 'You asked no such question. You can withdraw only your own.');
            if (Decision::query()->whereKey($decision->id)->where('status', 'pending')->update(['status' => 'withdrawn', 'answer' => Str::limit($reason, 1990, ''), 'answered_at' => now()]) !== 1) {
                throw new OperationException('invalid', "Question {$decision->id} is {$decision->status} already.");
            }
            $this->record($actor, 'decision.withdrawn', "{$agent->name} withdrew question {$decision->id}: ".Str::limit($reason, 120), "decision:{$decision->id}");
            $this->clearNeedsPerson($agent->id);
            $decision->workflow_run_id && $this->resumeWaitingRun((int) $decision->workflow_run_id);

            return ['withdrawn' => "question {$decision->id}"];
        }

        $approval = ApprovalRequest::query()->where('factory_id', $this->factory->id)->whereKey($approvalId)->first();
        if (! $approval || data_get($approval->requested_action, 'asked_by') !== $agent->name) {
            throw new OperationException('not_found', 'You asked for no such approval. You can withdraw only your own.');
        }
        if (ApprovalRequest::query()->whereKey($approval->id)->where('status', 'pending')->update(['status' => 'withdrawn', 'decided_at' => now()]) !== 1) {
            throw new OperationException('invalid', "Approval {$approval->id} is {$approval->status} already.");
        }
        $this->record($actor, 'approval.withdrawn', "{$agent->name} withdrew approval request {$approval->id}: ".Str::limit($reason, 120));

        return ['withdrawn' => "approval {$approval->id}"];
    }

    /**
     * A scheduled job ran on an agent: its prompt and the agent's answer go into that agent's conversation for the job, so a
     * person reads what the lead caught up on where they talk to it, collapsed under the job's name. Each job keeps one
     * conversation with its agent. Nothing is sent to the agent: this is a record, not a turn.
     */
    public function jobReport(CronJob $job, Agent $agent, string $prompt, string $answer): Conversation
    {
        $this->ownAgent($agent);
        $person = $this->factory->project->members()->wherePivot('role', 'owner')->orderBy('users.id')->first()
            ?? throw new OperationException('invalid', 'This project has no owner to keep the job conversation for.');
        $conversation = $this->factory->conversations()->where('agent_id', $agent->id)->where('cron_job_id', $job->id)->first();
        if (! $conversation) {
            $conversation = $this->factory->conversations()->create(['agent_id' => $agent->id, 'started_by_user_id' => $person->id, 'title' => Str::limit("Job: {$job->name}", 250, ''), 'cron_job_id' => $job->id]);
            app(ConversationStore::class)->storeConversation(SdkConversation::participantType($person), SdkConversation::participantKey($person), $conversation->title, $conversation->id);
        }

        $table = config('ai.conversations.tables.messages', 'agent_conversation_messages');
        $now = now();
        DB::table($table)->insert([
            ['id' => (string) Str::uuid7(), 'conversation_id' => $conversation->id, 'participant_type' => SdkConversation::participantType($person), 'participant_id' => SdkConversation::participantKey($person),
                'agent' => $agent->name, 'role' => 'user', 'content' => "[Automatic message: job {$job->id} ran.]\n<job_prompt>\n".trim($prompt)."\n</job_prompt>",
                'attachments' => '[]', 'steps' => '[]', 'usage' => '[]', 'meta' => '[]', 'status' => 'completed', 'created_at' => $now, 'updated_at' => $now],
            ['id' => (string) Str::uuid7(), 'conversation_id' => $conversation->id, 'participant_type' => null, 'participant_id' => null,
                'agent' => $agent->name, 'role' => 'assistant', 'content' => trim($answer) ?: '(no answer)',
                'attachments' => '[]', 'steps' => '[]', 'usage' => '[]', 'meta' => '[]', 'status' => 'completed', 'created_at' => $now->copy()->addSecond(), 'updated_at' => $now->copy()->addSecond()],
        ]);
        $conversation->touch();
        $this->record(Actor::system(), 'job.reported', "Job \"{$job->name}\" ran on {$agent->name}: ".Str::limit(trim($answer), 120), "conversation:{$conversation->id}");

        return $conversation;
    }

    /**
     * Send the person's screen to a page elsewhere on this server, such as another factory the meta-factory reaches. The
     * caller checks the agent may reach it; this only records where, so an open page follows once.
     */
    public function uiOpen(Actor $actor, string $url, string $label): void
    {
        $this->record($actor, 'ui.focus', "{$actor->name()} opened {$label}", null, ['url' => $url]);
    }

    private function ownDecision(Decision $decision): void
    {
        if ($decision->factory_id !== $this->factory->id) {
            throw new OperationException('not_found', 'No such question in this factory.');
        }
    }

    // --- pages ---------------------------------------------------------------------------------------------

    /** @param array{title: string, kind?: string, parent_id?: int|null, html?: string|null, evidence?: array<string, mixed>|null} $data */
    public function pageCreate(Actor $actor, array $data): Page
    {
        $parentId = $data['parent_id'] ?? null;
        if ($parentId && ! $this->factory->pages()->where('kind', 'folder')->whereKey($parentId)->exists()) {
            throw new OperationException('not_found', 'No such folder in this factory.');
        }

        $page = $this->factory->pages()->create([
            'title' => $data['title'], 'kind' => $data['kind'] ?? 'page', 'parent_id' => $parentId,
            'html' => $data['html'] ?? '', 'updated_by' => $actor->name(), 'evidence' => $actor->isAgent() ? ($data['evidence'] ?? null) : null,
            'agent_id' => $actor->agent?->id,
        ]);
        $this->record($actor, 'page.created', "Page created: {$page->title}", "page:{$page->id}");

        return $page;
    }

    /** @param array{title?: string, html?: string|null, evidence?: array<string, mixed>|null} $data */
    public function pageUpdate(Actor $actor, Page $page, array $data): Page
    {
        $this->own($page);
        // New content from a person is theirs, so what an agent looked at for the old content no longer describes it.
        if (! $actor->isAgent()) {
            unset($data['evidence']);
            array_key_exists('html', $data) && $data['html'] !== $page->html && $data['evidence'] = null;
        }
        $page->update($data + ['updated_by' => $actor->name()]);
        $this->record($actor, 'page.updated', "Page updated: {$page->title}", "page:{$page->id}");

        return $page;
    }

    /** Move a page or folder into a folder, or to the top level with null. A folder cannot go inside itself. */
    public function pageMove(Actor $actor, Page $page, ?int $parentId): Page
    {
        $this->own($page);
        $parent = $parentId === null ? null : $this->pageFind($parentId, 'folder');

        if ($parent && ($parent->id === $page->id || $this->isInside($parent, $page))) {
            throw new OperationException('invalid', 'A folder cannot be moved into itself or into something inside it.');
        }

        if ($page->parent_id !== $parent?->id) {
            $page->update(['parent_id' => $parent?->id, 'updated_by' => $actor->name()]);
            $this->record($actor, 'page.moved', "Moved \"{$page->title}\" to ".($parent ? "\"{$parent->title}\"" : 'the top level'), "page:{$page->id}");
        }

        return $page;
    }

    /**
     * Move several pages or folders at once. All or none: if one move is refused, nothing moves.
     *
     * @param  list<int>  $ids
     * @return int how many were moved
     */
    public function pagesMove(Actor $actor, array $ids, ?int $parentId): int
    {
        $ids = array_values(array_unique($ids));
        if (count($ids) > 200) {
            throw new OperationException('invalid', 'Move at most 200 items at once.');
        }

        return DB::transaction(function () use ($actor, $ids, $parentId) {
            $moved = 0;
            foreach ($ids as $id) {
                $page = $this->pageFind($id);
                $before = $page->parent_id;
                $this->pageMove($actor, $page, $parentId);
                $moved += $before === $page->parent_id ? 0 : 1;
            }

            return $moved;
        });
    }

    /**
     * Delete several pages or folders. Something inside a folder that is also listed goes with that folder.
     *
     * @param  list<int>  $ids
     * @return int how many pages and folders were deleted in all
     */
    public function pagesDelete(Actor $actor, array $ids): int
    {
        $ids = array_values(array_unique($ids));
        if (count($ids) > 200) {
            throw new OperationException('invalid', 'Delete at most 200 items at once.');
        }

        $pages = $this->factory->pages()->whereKey($ids)->get();

        // Approvals are asked for before the transaction starts. Inside it, a refused batch would also undo the request
        // that tells a person something is waiting.
        foreach ($pages as $page) {
            $this->requirePageDeleteApproval($actor, $page, 1 + $this->descendants($page));
        }

        return DB::transaction(function () use ($actor, $pages) {
            $deleted = 0;
            foreach ($pages as $page) {
                // Already gone with a folder that was deleted earlier in this batch.
                if ($this->factory->pages()->whereKey($page->id)->exists()) {
                    $deleted += $this->deletePageNow($actor, $page, 1 + $this->descendants($page));
                }
            }

            return $deleted;
        });
    }

    /** A copy of a page next to the original. Folders are not copied. */
    public function pageDuplicate(Actor $actor, Page $page): Page
    {
        $this->own($page);
        if ($page->kind !== 'page') {
            throw new OperationException('invalid', 'Only pages can be duplicated.');
        }

        return $this->pageCreate($actor, ['title' => Str::limit($page->title, 240, '').' copy', 'kind' => 'page', 'parent_id' => $page->parent_id, 'html' => $page->html]);
    }

    public function pageFind(int $id, ?string $kind = null): Page
    {
        return $this->factory->pages()->when($kind, fn ($q) => $q->where('kind', $kind))->whereKey($id)->first()
            ?? throw new OperationException('not_found', 'No such page in this factory.');
    }

    /**
     * Deleting a folder that has content is consequential, so an agent needs approval for it.
     *
     * @return int how many pages and folders were deleted
     */
    public function pageDelete(Actor $actor, Page $page): int
    {
        $this->own($page);
        $count = 1 + $this->descendants($page);
        $this->requirePageDeleteApproval($actor, $page, $count);

        return $this->deletePageNow($actor, $page, $count);
    }

    private function requirePageDeleteApproval(Actor $actor, Page $page, int $count): void
    {
        if ($count > 1) {
            $this->requireApproval($actor, "page.delete {$page->id} {$count}", "Delete folder \"{$page->title}\" and ".($count - 1).' item(s) inside it');
        }
    }

    /** A page and everything inside it are marked deleted at the same moment, which is how an undo finds them again. */
    private function deletePageNow(Actor $actor, Page $page, int $count): int
    {
        $this->factory->pages()->whereKey([$page->id, ...$this->descendantIds($page)])->update(['deleted_at' => now()]);
        $this->record($actor, 'page.deleted', "Deleted \"{$page->title}\"".($count > 1 ? ' and '.($count - 1).' item(s)' : ''), "page:{$page->id}");

        return $count;
    }

    // --- undo --------------------------------------------------------------------------------------------------

    /** Activity entries a person can undo, and the subject or payload that names what to put back. */
    public const UNDOABLE = ['page.deleted', 'work-item.dismissed', 'work-item.cleared'];

    /**
     * A person undoes a delete or a dismissal from the activity log, most often one an agent made on its own. Only a person
     * undoes: it is their check on what agents did without them. Returns what was put back, in words.
     */
    public function undo(Actor $actor, FactoryEvent $event): string
    {
        if ($event->factory_id !== $this->factory->id) {
            throw new OperationException('not_found', 'No such entry in this factory.');
        }
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a person undoes an entry in the activity log.');
        }

        return match ($event->kind) {
            'page.deleted' => $this->pageRestore($actor, $this->undoTargets($event)[0] ?? 0),
            'work-item.dismissed', 'work-item.cleared' => $this->workItemsRestore($actor, $this->undoTargets($event)),
            default => throw new OperationException('invalid', 'This entry cannot be undone.'),
        };
    }

    /**
     * What agents removed without a person that can still be undone and has not been kept: deletes and dismissals, newest
     * first. It stays in the main view until the person undoes it or keeps it, so nothing an agent did alone goes unseen.
     *
     * @return list<array{id: int, actor: string, kind: string, summary: string, at: string|null}>
     */
    public function doneWithoutYou(int $limit = 20): array
    {
        $events = $this->factory->events()->whereIn('kind', self::UNDOABLE)->where('actor', 'like', 'agent:%')
            ->where('id', '>', (int) data_get($this->factory->settings, 'done_without_you_kept', 0))->orderByDesc('id')->limit($limit)->get();
        $open = $this->undoable($events);

        return array_values($events->filter(fn (FactoryEvent $e) => in_array($e->id, $open, true))->map(fn (FactoryEvent $e) => [
            'id' => $e->id, 'actor' => Str::after($e->actor, 'agent:'), 'kind' => $e->kind, 'summary' => $e->summary, 'at' => $e->getAttribute('created_at')?->toIso8601String(),
            // Which record it was, such as "page 71", so two entries about things with the same name can be told apart.
            'what' => $e->subject && preg_match('/\\A([a-z-]+):(\\d+)\\z/', $e->subject, $m) ? str_replace('-', ' ', $m[1]).' '.$m[2] : null,
        ])->all());
    }

    /** A person keeps what agents did without them, up to an entry: it leaves the main view and stays undoable in the activity log. */
    public function doneWithoutYouKeep(Actor $actor, int $through): void
    {
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a person keeps what agents did without them.');
        }
        if (! $this->factory->events()->whereKey($through)->exists()) {
            throw new OperationException('not_found', 'No such entry in this factory.');
        }

        $kept = max($through, (int) data_get($this->factory->settings, 'done_without_you_kept', 0));
        $this->factory->update(['settings' => ['done_without_you_kept' => $kept] + (array) $this->factory->settings]);
        $this->record($actor, 'activity.kept', "Kept what agents did without you, up to entry {$kept}");
    }

    /**
     * Of the given entries, the ids of those that can still be undone: what they removed is still deleted or dismissed.
     *
     * @param  iterable<FactoryEvent>  $events
     * @return list<int>
     */
    public function undoable(iterable $events): array
    {
        $pageTargets = [];
        $itemTargets = [];
        foreach ($events as $event) {
            if ($event->kind === 'page.deleted') {
                $pageTargets[$event->id] = $this->undoTargets($event);
            } elseif (in_array($event->kind, self::UNDOABLE, true)) {
                $itemTargets[$event->id] = $this->undoTargets($event);
            }
        }
        $pages = $this->factory->pages()->onlyTrashed()->whereKey(array_merge([], ...array_values($pageTargets)))->pluck('id')->all();
        $items = $this->factory->workItems()->where('status', 'dismissed')->whereKey(array_merge([], ...array_values($itemTargets)))->pluck('id')->all();
        $open = fn (array $targets, array $still): array => array_keys(array_filter($targets, fn (array $ids): bool => array_intersect($ids, $still) !== []));

        return [...$open($pageTargets, $pages), ...$open($itemTargets, $items)];
    }

    /** @return list<int> */
    private function undoTargets(FactoryEvent $event): array
    {
        if ($event->kind === 'work-item.cleared') {
            return array_values(array_map('intval', (array) data_get($event->payload, 'work_item_ids', [])));
        }

        return preg_match('/\A(?:page|work-item):(\d+)\z/', (string) $event->subject, $m) ? [(int) $m[1]] : [];
    }

    /**
     * Put a deleted page back, with everything that was deleted with it. When the folder it was in has since been deleted
     * on its own, the page comes back at the top level.
     */
    private function pageRestore(Actor $actor, int $id): string
    {
        $page = $this->factory->pages()->onlyTrashed()->whereKey($id)->first()
            ?? throw new OperationException('invalid', 'This page is not deleted any more, or it was deleted for good.');

        $ids = [$page->id];
        $frontier = [$page->id];
        while ($frontier) {
            $frontier = $this->factory->pages()->onlyTrashed()->whereIn('parent_id', $frontier)->where('deleted_at', $page->deleted_at)->pluck('id')->all();
            $ids = [...$ids, ...$frontier];
        }

        DB::transaction(function () use ($page, $ids) {
            $this->factory->pages()->onlyTrashed()->whereKey($ids)->update(['deleted_at' => null]);
            if ($page->parent_id && ! $this->factory->pages()->whereKey($page->parent_id)->exists()) {
                $this->factory->pages()->whereKey($page->id)->update(['parent_id' => null]);
            }
        });

        $summary = "Restored \"{$page->title}\"".(count($ids) > 1 ? ' and '.(count($ids) - 1).' item(s)' : '');
        $this->record($actor, 'page.restored', $summary, "page:{$page->id}");

        return $summary;
    }

    /**
     * Put dismissed work items back to the status they had before. Items that are no longer dismissed are left alone.
     *
     * @param  list<int>  $ids
     */
    private function workItemsRestore(Actor $actor, array $ids): string
    {
        $items = $this->factory->workItems()->whereKey($ids)->where('status', 'dismissed')->get();
        if ($items->isEmpty()) {
            throw new OperationException('invalid', 'These work items are not dismissed any more.');
        }

        DB::transaction(function () use ($items) {
            foreach ($items as $item) {
                $item->update(['status' => $item->status_before_dismiss ?? 'pending', 'status_before_dismiss' => null]);
            }
        });

        $first = $items->first();
        $summary = $items->count() === 1 ? "Work item restored: {$first->title}" : "Restored {$items->count()} work items";
        $this->record($actor, 'work-item.restored', $summary, $items->count() === 1 ? "work-item:{$first->id}" : null, ['work_item_ids' => $items->pluck('id')->all()]);

        return $summary;
    }

    // --- work items ----------------------------------------------------------------------------------------

    public const WORK_ITEM_SOURCES = ['person', 'agent', 'cron', 'cli'];

    /**
     * A work item records who made it: a person in the client, an agent, a scheduled job or the CLI. An agent's item is
     * always the agent's, whatever it claims.
     *
     * @param  array{title: string, description?: string|null, conversation_id?: string|null, source?: string|null}  $data
     */
    public function workItemCreate(Actor $actor, array $data): WorkItem
    {
        // An agent's item is the agent's, unless it is drafting inside a scheduled job's run, which is how triage is counted.
        $source = $actor->isAgent() ? (($data['source'] ?? null) === 'cron' ? 'cron' : 'agent') : (in_array($data['source'] ?? null, self::WORK_ITEM_SOURCES, true) ? $data['source'] : ($actor->isHuman() ? 'person' : 'cron'));
        $item = $this->factory->workItems()->create([
            'title' => self::plainTitle($data['title']), 'description' => $data['description'] ?? null, 'conversation_id' => $data['conversation_id'] ?? null, 'source' => $source,
        ]);
        $this->record($actor, 'work-item.created', "Work item created: {$item->title}", "work-item:{$item->id}");

        return $item;
    }

    public function workItemFind(int $id): WorkItem
    {
        return $this->factory->workItems()->whereKey($id)->first() ?? throw new OperationException('not_found', 'No such work item in this factory. Call list_work_items to see the ids.');
    }

    /** Set an item aside without running it. It stays in the record but leaves the list. */
    public function workItemDismiss(Actor $actor, WorkItem $item): WorkItem
    {
        if ($item->factory_id !== $this->factory->id) {
            throw new OperationException('not_found', 'No such work item in this factory.');
        }
        if ($item->status === 'running' || $item->runs()->whereIn('status', ['pending', 'running'])->exists()) {
            throw new OperationException('invalid', 'This work item is running. Dismiss it after the run finishes.');
        }

        $item->update(['status' => 'dismissed', 'status_before_dismiss' => $item->status]);
        $this->record($actor, 'work-item.dismissed', "Work item dismissed: {$item->title}", "work-item:{$item->id}");

        return $item;
    }

    /**
     * Set aside work items in one go: the given ids, or every pending one when none are given. Items that are running,
     * have a run in progress or are already dismissed are left alone. An agent clearing more than one needs a person's
     * approval, bound to how many there are. Returns how many were dismissed.
     *
     * @param  list<int>|null  $ids
     */
    public function workItemsClear(Actor $actor, ?array $ids = null): int
    {
        if ($ids !== null && count($ids) > 200) {
            throw new OperationException('invalid', 'Clear at most 200 work items at once.');
        }

        $items = fn () => $this->factory->workItems()->whereNotIn('status', ['running', 'dismissed'])
            ->when($ids === null, fn ($q) => $q->where('status', 'pending'), fn ($q) => $q->whereKey($ids))
            ->whereDoesntHave('runs', fn ($q) => $q->whereIn('status', ['pending', 'running']));

        // The approval names each item and is bound to exactly these, so a yes never dismisses a different set of the same size.
        $listed = $items()->orderBy('id')->get(['id', 'title', 'status']);
        $count = $listed->count();
        if ($count > 1) {
            $ids = $listed->pluck('id')->implode(',');
            $this->requireApproval($actor, "work-items.clear {$count} ".substr(sha1($ids), 0, 16), "Dismiss {$count} work items", array_values($listed->map(fn ($w) => "#{$w->id} {$w->title} ({$w->status})")->all()));
        }

        return DB::transaction(function () use ($actor, $items) {
            $dismissed = $items()->get();
            foreach ($dismissed as $item) {
                $item->update(['status' => 'dismissed', 'status_before_dismiss' => $item->status]);
            }
            $dismissed->isNotEmpty() && $this->record($actor, 'work-item.cleared', "Dismissed {$dismissed->count()} work item(s)", null, ['work_item_ids' => $dismissed->pluck('id')->all()]);

            return $dismissed->count();
        });
    }

    /**
     * An agent brings a teammate's committed work into its own worktree, to run checks on it. Their uncommitted changes
     * are listed, not brought. Only an agent that works in its own copy, outside a run.
     *
     * @return array<string, mixed>
     */
    public function worktreeMerge(Actor $actor, string $handle): array
    {
        $agent = $actor->agent ?? throw new OperationException('denied', "Only an agent brings a teammate's branch into its own worktree.");
        $this->ownAgent($agent);
        if ($this->run) {
            throw new OperationException('invalid', "A run works only in its own copy and does not bring in a teammate's branch.");
        }
        if (! $agent->worksInOwnCopy()) {
            throw new OperationException('invalid', 'You have no worktree of your own: that needs the Worktrees harness and a tool that writes code.');
        }
        $from = WorkingCopy::ofTeammate($agent, $handle);
        $mine = WorkingCopy::forAgent($agent);
        if ($from->root === $mine->root) {
            throw new OperationException('invalid', 'That is your own worktree.');
        }

        $result = $mine->mergeFrom($from);
        $result['not_brought'] = array_column($from->changes()['files'] ?? [], 'path');
        $this->record($actor, 'worktree.merged', "{$agent->name} brought {$handle}'s branch {$result['branch']} into its worktree (".count($result['commits']).' commits)', "agent:{$agent->id}", ['from' => $handle, 'commits' => count($result['commits'])]);

        return $result;
    }

    /**
     * A person saves a file they edited in an agent's worktree. Refused when the file changed since they opened it, so
     * an agent's newer write is never lost without them seeing it. Agents write with write_file and edit_file.
     *
     * @param  string  $was  sha1 of the file as the person opened it
     * @return array{path: string, bytes: int, created: bool, sha1: string}
     */
    public function worktreeFileSave(Actor $actor, Agent $agent, string $path, string $content, string $was): array
    {
        $actor->user ?? throw new OperationException('denied', 'Only a person edits a file here. An agent uses write_file or edit_file.');
        $this->ownAgent($agent);
        $copy = WorkingCopy::forAgent($agent);
        if (! $agent->worksInOwnCopy() || ! $copy->exists()) {
            throw new OperationException('not_found', "{$agent->name} has no worktree.");
        }
        if (sha1_file($copy->fileToRead($path)) !== $was) {
            throw new OperationException('invalid', 'The file changed since you opened it, probably by the agent. Open it again to see the new version, then make your edit.');
        }

        $result = $copy->write($path, $content, whole: true);
        $this->record($actor, 'worktree.edited', "{$actor->user->name} edited {$result['path']} in {$agent->name}'s worktree", "agent:{$agent->id}", ['path' => $result['path'], 'bytes' => $result['bytes']]);

        return $result + ['sha1' => sha1($content)];
    }

    // --- conversations -------------------------------------------------------------------------------------

    /** Start a conversation with one of this factory's agents: the lead unless another is named. A person starts it, so their name is on it. */
    public function conversationStart(Actor $actor, ?Agent $agent = null): Conversation
    {
        $user = $actor->user ?? throw new OperationException('denied', 'Only a person can start a conversation.');
        $agent && $this->ownAgent($agent);
        $agent ??= $this->factory->lead() ?? throw new OperationException('invalid', 'This factory has no agent yet.');

        // Starting again while the last one is still empty gives that one back, so empty conversations do not pile up.
        $empty = $this->factory->conversations()->where('agent_id', $agent->id)->whereNull('parent_conversation_id')->where('started_by_user_id', $user->id)->where('title', 'New conversation')->where('turn_status', 'idle')->orderByDesc('created_at')->get()
            ->first(fn (Conversation $c) => ! DB::table('agent_conversation_messages')->where('conversation_id', $c->id)->exists());
        if ($empty) {
            return $empty;
        }

        $conversation = $this->factory->conversations()->create(['agent_id' => $agent->id, 'started_by_user_id' => $user->id, 'title' => 'New conversation']);
        app(ConversationStore::class)->storeConversation(SdkConversation::participantType($user), SdkConversation::participantKey($user), $conversation->title, $conversation->id);

        return $conversation;
    }

    /**
     * Hand a message to the agent. Only one answer is in progress at a time.
     *
     * @param  list<string>  $images  paths of attached pictures on the private disk
     */
    public function conversationSend(Actor $actor, Conversation $conversation, string $message, array $images = []): void
    {
        $user = $actor->user ?? throw new OperationException('denied', 'Only a person can message the agent.');
        if ($conversation->factory_id !== $this->factory->id) {
            throw new OperationException('not_found', 'No such conversation in this factory.');
        }

        if ($images) {
            $agent = $conversation->agent;
            $provider = $agent?->provider ?: (string) config('factory.default_provider');
            $model = $agent?->model ?: config('factory.default_model');
            if (app(ModelCatalog::class)->visionOf($provider, $model) === false) {
                throw new OperationException('invalid', "This agent's model ({$provider} {$model}) cannot see pictures. Pick a model that can in Settings, Model (the models marked vision), then send again.");
            }
        }

        $this->claimTurn($conversation, $message, 'The agent is still answering the last message.');

        ReplyToConversation::dispatch($conversation->id, $user->id, $message, $images);
        $this->record($actor, 'conversation.message', 'Message sent: '.Str::limit($message, 80).($images ? ' (+'.count($images).' picture'.(count($images) === 1 ? '' : 's').')' : ''), "conversation:{$conversation->id}");
        $this->clearNeedsPerson($conversation->agent_id);
    }

    /**
     * An agent that said only the person can unblock it is unblocked once the person answers it: its needs-person status is
     * cleared, so the status line stops asking for the person. The agent sets a new status itself when it has one.
     */
    private function clearNeedsPerson(?int $agentId): void
    {
        $agentId && Agent::query()->whereKey($agentId)->where('factory_id', $this->factory->id)->where('status_state', 'needs-person')
            ->update(['status_state' => null, 'status_text' => null, 'status_at' => now()]);
    }

    /**
     * A person stops the answer in progress. The model call that is running cannot be cut off, so the turn is marked as
     * stopping: every tool call from then on is refused, which ends the answer at its next step, and no new message is
     * taken until it has ended. Returns false when nothing was being answered.
     */
    public function conversationStop(Actor $actor, Conversation $conversation): bool
    {
        if ($conversation->factory_id !== $this->factory->id) {
            throw new OperationException('not_found', 'No such conversation in this factory.');
        }
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a person can stop an answer.');
        }

        $stopped = Conversation::query()->whereKey($conversation->id)->where('turn_status', 'thinking')->update(['turn_status' => 'stopping']) === 1;
        $stopped && $this->record($actor, 'conversation.stopped', 'Answer stopped', "conversation:{$conversation->id}");

        return $stopped;
    }

    /** Delete a conversation and its messages for good. One that is being answered is left alone. */
    public function conversationDelete(Actor $actor, Conversation $conversation): void
    {
        if ($conversation->factory_id !== $this->factory->id) {
            throw new OperationException('not_found', 'No such conversation in this factory.');
        }
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a person can delete a conversation.');
        }
        if (in_array($conversation->turn_status, ['thinking', 'stopping'], true)) {
            throw new OperationException('invalid', 'The agent is still answering here. Delete it after the answer.');
        }

        $conversation->delete();
        $this->record($actor, 'conversation.deleted', 'Conversation deleted: '.Str::limit($conversation->title, 80));
    }

    /** Delete a work item with its runs and results for good. One that is running is left alone. */
    public function workItemDelete(Actor $actor, WorkItem $item): void
    {
        if ($item->factory_id !== $this->factory->id) {
            throw new OperationException('not_found', 'No such work item in this factory.');
        }
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a person can delete a work item.');
        }
        if ($item->status === 'running' || $item->runs()->whereIn('status', ['pending', 'running'])->exists()) {
            throw new OperationException('invalid', 'This work item is running. Delete it after the run finishes.');
        }

        $item->delete();
        $this->record($actor, 'work-item.deleted', "Work item deleted: {$item->title}");
    }

    /**
     * A message from another factory reaches this factory's lead: it starts a new conversation with the lead, in the name of
     * the person the turn runs for, and the lead answers it there. It carries no approval or permission of the sender's.
     */
    public function mailboxDeliver(Actor $actor, User $for, string $text): Conversation
    {
        $lead = $this->factory->lead() ?? throw new OperationException('invalid', 'That factory has no lead to receive the message.');
        $conversation = $this->factory->conversations()->create(['agent_id' => $lead->id, 'started_by_user_id' => $for->id, 'title' => 'New conversation']);
        app(ConversationStore::class)->storeConversation(SdkConversation::participantType($for), SdkConversation::participantKey($for), $conversation->title, $conversation->id);

        $this->claimTurn($conversation, $text, 'The lead is still answering.');
        ReplyToConversation::dispatch($conversation->id, $for->id, $text);
        $this->record($actor, 'mailbox.received', 'Mailbox message from '.$actor->label().': '.Str::limit($text, 80), "conversation:{$conversation->id}");

        return $conversation;
    }

    /**
     * A person marks an empty factory live: from now on it runs work and its scheduled jobs fire. Only a person decides
     * this; an owner prepares the factory before it.
     */
    public function goLive(Actor $actor, ?string $reason = null): void
    {
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a person marks a factory live.');
        }
        if ($this->factory->stage() !== 'empty') {
            throw new OperationException('invalid', 'This factory is running already.');
        }
        $this->factory->update(['settings' => ['stage' => 'running'] + (array) $this->factory->settings]);
        $this->recordChange($actor, 'stage', 'project', ['stage' => 'empty'], ['stage' => 'running'], $reason);
        $this->record($actor, 'factory.live', "{$this->factory->name} is live: it runs work and its scheduled jobs fire".($reason ? ". {$reason}" : ''));
    }

    /**
     * Retire the factory: it starts no work, and its scheduled jobs are switched off. Nothing is deleted, and restore puts
     * it back with the jobs it had on. A person retires; an agent asks the meta-factory, where a person approves.
     */
    public function retire(Actor $actor, ?string $reason = null): void
    {
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a person retires a factory. An agent asks for it with retire_factory.');
        }
        if ($this->factory->isRetired()) {
            throw new OperationException('invalid', 'This factory is retired already.');
        }
        if ($this->factory->isMeta()) {
            throw new OperationException('invalid', 'The meta-factory is not retired. Delete it in its settings if you mean to.');
        }
        $jobs = $this->factory->cronJobs()->where('enabled', true)->pluck('id')->all();
        $this->factory->cronJobs()->whereIn('id', $jobs)->update(['enabled' => false]);
        $before = $this->factory->status;
        $this->factory->update(['status' => 'archived', 'settings' => ['retired_cron' => $jobs] + (array) $this->factory->settings]);
        $this->recordChange($actor, 'stage', 'project', ['status' => $before], ['status' => 'archived', 'cron_switched_off' => count($jobs)], $reason);
        $this->record($actor, 'factory.retired', "{$this->factory->name} is retired".($jobs ? ', with '.count($jobs).' scheduled jobs switched off' : '').($reason ? ": {$reason}" : ''));
    }

    /** A person brings a retired factory back, with the scheduled jobs it had on. */
    public function restore(Actor $actor, ?string $reason = null): void
    {
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a person restores a factory.');
        }
        if (! $this->factory->isRetired()) {
            throw new OperationException('invalid', 'This factory is not retired.');
        }
        $jobs = array_map('intval', (array) data_get($this->factory->settings, 'retired_cron', []));
        $this->factory->cronJobs()->whereIn('id', $jobs)->update(['enabled' => true]);
        $this->factory->update(['status' => 'active', 'settings' => array_diff_key((array) $this->factory->getAttribute('settings'), ['retired_cron' => true])]);
        $this->recordChange($actor, 'stage', 'project', ['status' => 'archived'], ['status' => 'active', 'cron_switched_on' => count($jobs)], $reason);
        $this->record($actor, 'factory.restored', "{$this->factory->name} is restored".($jobs ? ', with its '.count($jobs).' scheduled jobs on again' : ''));
    }

    /** The factory's mission, changed in its change log. An agent says why. */
    public function missionSet(Actor $actor, string $mission, ?string $reason = null): void
    {
        $mission = trim($mission);
        if ($mission === '' || mb_strlen($mission) > 2000) {
            throw new OperationException('invalid', 'A mission is one to 2000 characters.');
        }
        if ($mission === (string) $this->factory->mission) {
            return;
        }
        $this->requireReason($actor, $reason, ['mission']);
        $before = $this->factory->mission;
        $this->factory->update(['mission' => $mission]);
        $this->recordChange($actor, 'mission', 'project', ['mission' => $before], ['mission' => $mission], $reason);
        $this->record($actor, 'factory.mission', 'Mission changed: '.Str::limit($mission, 120));
    }

    /**
     * A row in this factory's change log that says it moved to a newer blueprint version. Written by the meta-factory's
     * upgrade, after the team changes it made, which have rows of their own.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function blueprintUpgraded(Actor $actor, array $before, array $after, ?string $reason): void
    {
        $this->recordChange($actor, 'blueprint_upgrade', 'project', $before, $after, $reason);
    }

    /** Only one answer is in progress in a conversation. Whoever sets it to thinking owns the next turn. */
    private function claimTurn(Conversation $conversation, string $message, string $busy): void
    {
        $claimed = Conversation::query()->whereKey($conversation->id)->whereNotIn('turn_status', ['thinking', 'stopping'])->update([
            'turn_status' => 'thinking', 'pending_input' => $message, 'turn_error' => null,
            'title' => $conversation->title === 'New conversation' ? Str::limit($message, 60) : $conversation->title,
        ]);

        if ($claimed !== 1) {
            throw new OperationException('invalid', $busy);
        }
    }

    // --- team ----------------------------------------------------------------------------------------------

    /** @return Collection<int, Agent> the lead first, then members in the order they joined */
    public function team()
    {
        return $this->factory->agents()->orderByRaw('role = ? desc', [Agent::LEAD])->orderBy('id')->get();
    }

    public function teamFind(string $handle): Agent
    {
        return $this->factory->agents()->where('handle', $handle)->first() ?? throw new OperationException('not_found', "No team member is called \"{$handle}\". Call list_team to see the handles.");
    }

    /**
     * Add a member to the team. An agent may only do this as the lead. The member starts with the factory's default
     * tools and none of the team tools, and with the lead's model so the team behaves alike until someone tunes it.
     *
     * A preset gives the member a ready role: its name, lane and prompt, each of which the caller can still override.
     *
     * @param  array{name?: string|null, lane?: string|null, instructions?: string|null, preset?: string|null}  $data
     */
    public function teamAdd(Actor $actor, array $data): Agent
    {
        $preset = filled($data['preset'] ?? null) ? (string) $data['preset'] : null;
        if ($preset !== null && ! array_key_exists($preset, AgentPresets::all())) {
            throw new OperationException('invalid', 'Unknown preset. Use one of: '.implode(', ', array_keys(AgentPresets::all())).'.');
        }
        $from = $preset ? AgentPresets::get($preset) : null;
        $data = ['name' => trim((string) ($data['name'] ?? '')) ?: ($from['agent'] ?? null), 'lane' => trim((string) ($data['lane'] ?? '')) ?: ($from['mission'] ?? null), 'instructions' => trim((string) ($data['instructions'] ?? '')) ?: ($from['instructions'] ?? null)];
        $extra = $from['tools'] ?? [];

        if ($actor->isAgent() && ! $actor->agent?->isLead()) {
            throw new OperationException('denied', 'Only the team lead can add a member.');
        }

        $max = (int) config('factory.team.max_members');
        $lead = $this->factory->lead();

        $member = DB::transaction(function () use ($data, $max, $lead, $extra) {
            // Count and create under a lock on the factory row, so two adds cannot both take the last place or the same handle.
            FactoryInstance::query()->whereKey($this->factory->id)->lockForUpdate()->first();
            $members = $this->factory->agents()->where('role', Agent::MEMBER)->count();
            if ($members >= $max) {
                throw new OperationException('denied', "A team has at most {$max} members.");
            }

            $handle = Agent::nextHandle($this->factory->id);
            $name = trim((string) ($data['name'] ?? '')) ?: 'Member '.substr($handle, 7);
            $slug = Str::slug($name);
            if ($slug !== '' && $slug !== Agent::LEAD && ! $this->factory->agents()->where('handle', $slug)->exists()) {
                $handle = Str::limit($slug, 40, '');
            }

            $inherit = $lead && $lead->runtime === 'laravel-ai' ? ['provider' => $lead->provider, 'model' => $lead->model, 'reasoning' => $lead->reasoning, 'context' => $lead->context] : [];
            $member = $this->factory->agents()->create($inherit + [
                'role' => Agent::MEMBER, 'handle' => $handle, 'name' => $name, 'lane' => trim((string) ($data['lane'] ?? '')) ?: null,
                'instructions' => trim((string) ($data['instructions'] ?? '')) ?: config('factory.default_agent.instructions'),
            ] + array_intersect_key(config('factory.default_agent'), array_flip(['runtime', 'provider', 'model'])));
            $member->tools()->sync($this->factory->defaultToolIds($extra)->mapWithKeys(fn ($id) => [$id => ['enabled' => true]])->all());

            return $member;
        });
        $this->record($actor, 'team.added', "Team member added: {$member->name} ({$member->handle})".($member->lane ? ', lane: '.Str::limit($member->lane, 80) : ''), "agent:{$member->id}");
        $this->leadStepsBack($actor);
        $this->teamCatchUp();

        return $member;
    }

    /**
     * Give a new factory the team of a template: the lead and each member run on the template's runtime and model, each member is added with its lane and prompt, and the coding tools the
     * template names are switched on for it. A person chose the template, and that choice is the approval for those tools, so
     * an agent cannot start a factory from one. Only a factory with no members yet can take a template.
     *
     * @return list<Agent>
     */
    public function templateApply(Actor $actor, string $key): array
    {
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a person starts a factory from a template.');
        }
        // A template is the active version of a blueprint. The templates in code are only its first version's seed.
        $blueprint = Blueprints::active($key) ?? throw new OperationException('invalid', 'Unknown template. Use one of: '.implode(', ', Blueprints::activeKeys()).'.');
        $template = ['name' => $blueprint->name] + $blueprint->body;
        if ($this->factory->agents()->where('role', Agent::MEMBER)->exists()) {
            throw new OperationException('invalid', 'This factory already has a team.');
        }
        if ($key === 'meta' && FactoryInstance::query()->whereKeyNot($this->factory->id)->where('settings->kind', 'meta')->exists()) {
            throw new OperationException('invalid', 'This server already has a meta-factory. There is one per server.');
        }

        // The whole team runs on the template's runtime and model. A model name belongs to one runtime, so no provider is kept.
        $runs = ['runtime' => $template['runtime'], 'provider' => null, 'model' => $template['model']];
        $lead = $this->factory->lead();
        $why = "Started from the {$template['name']} template";
        $lead && $this->agentSettingsUpdate($actor, $lead, $runs + (isset($template['lead_instructions']) ? ['instructions' => $template['lead_instructions']] : []) + ['reason' => $why]);
        $lead && isset($template['lead_duty']) && $this->agentDutySet($actor, $lead, $template['lead_duty'], $why);
        $lead && isset($template['lead_list']) && $this->agentListSet($actor, $lead, $template['lead_list']);
        $lead && filled($template['lead_harnesses_off'] ?? null) && $this->agentHarnessesOff($actor, $lead, $template['lead_harnesses_off'], $template['lead_tools'] ?? [], $why);
        filled($template['collections'] ?? null) && Collections::for($this->factory)->apply($actor, $template['collections'], $why);

        $members = [];
        foreach ($template['members'] as $spec) {
            $member = $this->teamAdd($actor, array_intersect_key($spec, array_flip(['name', 'lane', 'instructions', 'preset'])));
            // A member that names its own runtime or model runs on it; the rest of the team runs on the template's.
            $own = isset($spec['runtime']) || isset($spec['model']) ? ['runtime' => $spec['runtime'] ?? $runs['runtime'], 'provider' => null, 'model' => $spec['model'] ?? $runs['model']] : $runs;
            $this->teamUpdate($actor, $member, $own + ['reason' => $why] + (filled($spec['tools'] ?? null) ? ['enable_tools' => $spec['tools']] : []));
            isset($spec['duty']) && $this->agentDutySet($actor, $member, $spec['duty'], $why);
            isset($spec['list']) && $this->agentListSet($actor, $member, $spec['list']);
            isset($spec['jobs']) && $this->agentJobsSet($actor, $member, $spec['jobs']);
            filled($spec['harnesses_off'] ?? null) && $this->agentHarnessesOff($actor, $member, $spec['harnesses_off'], $spec['tools'] ?? [], $why);
            $members[] = $member;
        }

        // The lead's own tools from the blueprint go on after the members joined: the first member makes the lead step back
        // from its reading tools, and a blueprint that names one of them for its lead means it to keep it.
        if ($lead && filled($template['lead_tools'] ?? null)) {
            $before = $lead->tools()->wherePivot('enabled', true)->pluck('name')->sort()->values()->all();
            $ids = ToolDefinition::query()->where('approved', true)->whereIn('name', $template['lead_tools'])->pluck('id');
            $lead->tools()->syncWithoutDetaching($ids->mapWithKeys(fn ($id) => [$id => ['enabled' => true]])->all());
            $after = $lead->tools()->wherePivot('enabled', true)->pluck('name')->sort()->values()->all();
            $before !== $after && $this->recordChange($actor, 'tools', "agent:{$lead->id}", ['enabled' => $before], ['enabled' => $after], $why);
        }

        // Which blueprint version it started from, so its owner can propose a backport and a person can see what it missed since.
        $this->factory->update(['settings' => ['template' => $key, 'blueprint' => ['key' => $key, 'version' => $blueprint->version]] + ($key === 'meta' ? ['kind' => 'meta'] : []) + (array) $this->factory->settings]);
        $this->record($actor, 'factory.template', "Started from the {$template['name']} template ({$blueprint->ref()}): ".implode(', ', array_map(fn (Agent $m): string => $m->name, $members)));

        return $members;
    }

    /**
     * Change a member: its name, lane, prompt, runtime, model or reasoning, and which tools it has. The lead tunes members with
     * this, and uses its own settings tool for itself. Switching a tool off is free. Switching one on gives the member a
     * new ability, so an agent needs a person's approval for exactly that list, and the team tools are never given to a member.
     *
     * @param  array<string, mixed>  $data  any of name, lane, instructions, provider, model, reasoning, enable_tools, disable_tools
     * @return array{updated: list<string>, tools_on: list<string>, tools_off: list<string>}
     */
    public function teamUpdate(Actor $actor, Agent $member, array $data): array
    {
        $this->ownAgent($member);
        if ($actor->isAgent() && ! $actor->agent?->isLead()) {
            throw new OperationException('denied', 'Only the team lead can change a member.');
        }
        if ($member->isLead()) {
            throw new OperationException('invalid', 'That is the lead. Change your own settings with update_settings.');
        }

        $on = array_values(array_unique($data['enable_tools'] ?? []));
        $off = array_values(array_unique($data['disable_tools'] ?? []));
        $known = ToolDefinition::query()->where('approved', true)->whereIn('name', [...$on, ...$off])->pluck('id', 'name');
        if ($unknown = array_diff([...$on, ...$off], $known->keys()->all())) {
            throw new OperationException('invalid', 'Unknown tools: '.implode(', ', $unknown).'.');
        }
        if ($team = array_intersect($on, ToolRegistry::TEAM)) {
            throw new OperationException('denied', 'A member cannot have the team tools: '.implode(', ', $team).'.');
        }

        // Only tools the member does not already have count as new, and they are asked for before anything else changes.
        $has = $member->tools()->wherePivot('enabled', true)->pluck('name')->all();
        $new = array_values(array_diff($on, $has));
        sort($new);
        $off = array_values(array_intersect($off, $has));
        ($new || $off) && $this->requireReason($actor, $data['reason'] ?? null, ['tools']);
        if ($new) {
            $this->requireApproval($actor, "team.tools {$member->id} ".implode(',', $new), "Give {$member->name} ({$member->handle}) the tools: ".implode(', ', $new));
        }

        // A paragraph to add goes under the prompt the member has, which stays as it is.
        if (filled($data['add_instructions'] ?? null)) {
            $data['instructions'] = rtrim((string) $member->instructions)."\n\n".trim((string) $data['add_instructions']);
            if (mb_strlen($data['instructions']) > 20000) {
                throw new OperationException('invalid', 'That would make the prompt longer than 20000 characters. Read it with list_team and send a shorter whole prompt in instructions.');
            }
        }
        // A runtime change goes through the same check as an agent changing its own: a person approves that exact switch.
        $settings = array_intersect_key($data, array_flip(['name', 'lane', 'instructions', 'provider', 'model', 'reasoning', 'runtime']));
        $settingsReason = isset($data['reason']) ? ['reason' => $data['reason']] : [];
        // A prompt the lead wrote is usually a few lines. The shared rules about tools and honesty are kept under it.
        if ($actor->isAgent() && filled($settings['instructions'] ?? null) && ! str_contains($settings['instructions'], 'How you work:')) {
            $settings['instructions'] = trim($settings['instructions'])."\n".AgentPresets::groundRules();
        }

        // Asked for here and not inside the transaction below, where a refusal would also undo the request for approval.
        $switching = isset($settings['runtime']) && $settings['runtime'] !== $member->runtime;
        $switching && $this->agentSettingsUpdate($actor, $member, ['runtime' => $settings['runtime']] + $settingsReason);
        unset($settings['runtime']);

        DB::transaction(function () use ($actor, $member, $settings, $settingsReason, $new, $off, $known) {
            $settings && $this->agentSettingsUpdate($actor, $member, $settings + $settingsReason);
            foreach ($new as $name) {
                $member->tools()->syncWithoutDetaching([$known[$name] => ['enabled' => true]]);
            }
            $off && DB::table('factory_agent_tool')->where('agent_id', $member->id)->whereIn('tool_id', $known->only($off)->values())->update(['enabled' => false]);
        });
        ($new || $off) && $this->recordChange($actor, 'tools', "agent:{$member->id}", ['enabled' => array_values($has)], ['enabled' => array_values(array_diff(array_unique([...$has, ...$new]), $off))], $data['reason'] ?? null);
        ($new || $off) && $this->record($actor, 'team.tools', "Tools changed for {$member->handle}".($new ? ', on: '.implode(', ', $new) : '').($off ? ', off: '.implode(', ', $off) : ''), "agent:{$member->id}");

        return ['updated' => [...array_keys($settings), ...($switching ? ['runtime'] : [])], 'tools_on' => $new, 'tools_off' => $off];
    }

    /**
     * Take a member off the team for good. Its conversations are kept and move to the lead's list. An agent needs a
     * person's approval, and a member that is in the middle of an answer is left alone.
     */
    public function teamRemove(Actor $actor, Agent $member): void
    {
        $this->ownAgent($member);
        if ($actor->isAgent() && ! $actor->agent?->isLead()) {
            throw new OperationException('denied', 'Only the team lead can remove a member.');
        }
        if ($member->isLead()) {
            throw new OperationException('invalid', 'The lead cannot be removed.');
        }
        if ($this->factory->conversations()->where('agent_id', $member->id)->where('turn_status', 'thinking')->exists()) {
            throw new OperationException('invalid', "{$member->handle} is working. Remove it after it has answered.");
        }
        $this->requireApproval($actor, "team.remove {$member->id}", "Remove team member {$member->name} ({$member->handle})");

        $member->delete();
        $this->record($actor, 'team.removed', "Team member removed: {$member->name} ({$member->handle})");
    }

    /**
     * Once the team has a member, the lead runs the team and stops doing its work: the tools for reading the project and
     * for one-off subagents are switched off for it. This happens once, when the first member joins, so a person who
     * switches one back on in Settings keeps it. Returns the names that were switched off.
     *
     * @return list<string>
     */
    public function leadStepsBack(Actor $actor): array
    {
        $lead = $this->factory->lead();
        if (! $lead?->isLead() || $this->factory->agents()->where('role', Agent::MEMBER)->count() !== 1) {
            return [];
        }

        $tools = $lead->tools()->wherePivot('enabled', true)->whereIn('name', (array) config('factory.team.lead_gives_up'))->get();
        if ($tools->isEmpty()) {
            return [];
        }

        DB::table('factory_agent_tool')->where('agent_id', $lead->id)->whereIn('tool_id', $tools->pluck('id'))->update(['enabled' => false]);
        $names = array_values($tools->pluck('name')->map(fn (mixed $name): string => (string) $name)->all());
        $this->record($actor, 'team.lead-steps-back', "{$lead->name} now runs the team and passes work to members. Switched off for it: ".implode(', ', $names), "agent:{$lead->id}");

        return $names;
    }

    /**
     * An agent says where it stands, in one line. It is the agent's own word, shown to the person on the team and to
     * the other agents in list_team. It changes nothing else: the work a status describes is in the conversations.
     */
    public function teamStatus(Actor $actor, string $state, ?string $text): Agent
    {
        $agent = $actor->agent ?? throw new OperationException('denied', 'Only an agent sets a status, and only its own.');
        $this->ownAgent($agent);
        if (! in_array($state, Agent::STATES, true)) {
            throw new OperationException('invalid', 'A status is one of: '.implode(', ', Agent::STATES).'.');
        }

        // One line, whatever the agent wrote: line breaks become spaces before the marks are taken off.
        $text = trim((string) preg_replace('/\s+/', ' ', (string) $text));
        $text = $text === '' ? '' : Str::limit(self::plainTitle($text), 140, '');
        $agent->update(['status_state' => $state, 'status_text' => $text === '' ? null : $text, 'status_at' => now()]);
        $this->record($actor, 'team.status', "{$agent->handle} is {$state}".($text === '' ? '' : ": {$text}"), "agent:{$agent->id}");

        return $agent;
    }

    /**
     * The lead stops what a member is answering now. The member's turn ends at its next step, like a person pressing Stop,
     * and what it already saved is kept. Nothing happens when the member is not answering.
     *
     * @return array{member: string, stopped: int}
     */
    public function teamInterrupt(Actor $actor, Agent $member): array
    {
        $this->ownAgent($member);
        if ($actor->isAgent() && ! $actor->agent?->isLead()) {
            throw new OperationException('denied', 'Only the team lead can interrupt a member.');
        }
        if ($member->isLead()) {
            throw new OperationException('invalid', 'The lead cannot be interrupted this way. A person stops the lead with Stop.');
        }

        $stopped = Conversation::query()->where('factory_id', $this->factory->id)->where('agent_id', $member->id)->where('turn_status', 'thinking')->update(['turn_status' => 'stopping']);
        $stopped && $this->record($actor, 'team.interrupted', "{$member->handle} was interrupted", "agent:{$member->id}");

        return ['member' => $member->handle, 'stopped' => $stopped];
    }

    /**
     * The lead catches up on the team every so often by itself, so a person does not have to ask. It is a scheduled job like
     * any other, which the person can see, slow down or switch off in Settings, Cron. It is made once, when the team gets
     * its first member, and never again if the person deletes it.
     */
    public function teamCatchUp(): ?CronJob
    {
        $config = (array) config('factory.team.catch_up');
        if (! ($config['enabled'] ?? false) || $this->factory->agents()->where('role', Agent::MEMBER)->count() !== 1 || $this->factory->cronJobs()->where('name', $config['name'])->exists()) {
            return null;
        }

        return $this->cronCreate(Actor::system(), ['name' => $config['name'], 'schedule' => $config['schedule'], 'prompt' => $config['prompt'], 'enabled' => true]);
    }

    /**
     * The person members' turns run for when an agent messages the team from a run: whoever started the run, or for a
     * scheduled job, which nobody started, the project's first owner. The name is for the record and gives no extra rights.
     */
    public function runPerson(StepRun $step): User
    {
        return User::query()->find($step->workflowRun?->requested_by_user_id)
            ?? $this->factory->project->members()->wherePivot('role', 'owner')->orderBy('factory_project_user.created_at')->orderBy('users.id')->first()
            ?? throw new OperationException('invalid', 'This project has no owner, so there is nobody for the member to work for. Say so in your answer.');
    }

    // --- agent settings ------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function agentSettings(Agent $agent): array
    {
        $this->ownAgent($agent);
        $context = (array) $agent->context + ['window' => config('factory.default_context_window'), 'compact_at_pct' => 70, 'force_at_pct' => 90, 'bar' => 'inline', 'compaction' => true, 'chat_lines' => 0];

        return [
            'name' => $agent->name, 'handle' => $agent->handle, 'role' => $agent->role, 'lane' => $agent->lane, 'instructions' => $agent->instructions,
            'provider' => $agent->provider ?: config('factory.default_provider'), 'model' => $agent->model ?: config('factory.default_model'),
            'reasoning' => $agent->reasoning, 'context_window' => (int) $context['window'], 'compact_at_pct' => (int) $context['compact_at_pct'],
            'force_at_pct' => (int) $context['force_at_pct'], 'context_bar' => $context['bar'], 'compaction' => (bool) $context['compaction'], 'chat_lines' => (int) $context['chat_lines'],
            'theme' => $this->theme($agent), 'themes' => self::THEMES,
            'hotkeys' => collect((array) config('factory.hotkeys'))->mapWithKeys(fn (array $k) => [$k[0] => $k[1]])->all(),
        ];
    }

    /**
     * Keys: name, lane, instructions, provider, model, reasoning, runtime, context_window, compact_at_pct, force_at_pct, context_bar, compaction, chat_lines.
     * Whether an agent may do this is decided by whether it has the update_settings tool enabled, not per change.
     * The exception is the runtime: a CLI runtime runs outside the factory's tool checks, so an agent needs a person's approval for that exact switch.
     *
     * @param  array<string, mixed>  $data
     */
    public function agentSettingsUpdate(Actor $actor, Agent $agent, array $data): Agent
    {
        $this->ownAgent($agent);
        $current = $this->agentSettings($agent);
        $reason = isset($data['reason']) ? trim((string) $data['reason']) : null;
        unset($data['reason']);
        $logged = $this->settingsChanges($agent, $data);
        $logged !== [] && $this->requireReason($actor, $reason, array_keys($logged));

        // Asked first, so a refused or pending switch changes nothing else in the same call.
        if (isset($data['runtime']) && $data['runtime'] !== $agent->runtime) {
            $this->requireApproval($actor, "agent.runtime {$agent->id} {$data['runtime']}", "Switch agent \"{$agent->name}\" from {$agent->runtime} to {$data['runtime']}".($data['runtime'] === 'laravel-ai' ? '' : ($data['runtime'] === 'claude-cli' ? '. Its own file tools only read, and it keeps the factory tools that are switched on for it' : '. It will run read-only without the factory tools, and only a person can switch it back')));
        }

        if (($data['force_at_pct'] ?? $current['force_at_pct']) <= ($data['compact_at_pct'] ?? $current['compact_at_pct'])) {
            throw new OperationException('invalid', 'The force threshold must be higher than the compact threshold.');
        }

        // A model name belongs to one runtime. Without a new one, the old name must not follow the agent to the other runtime.
        if (isset($data['runtime']) && $data['runtime'] !== $agent->runtime && empty($data['model'])) {
            $data['model'] = null;
        }

        $context = (array) $agent->context;
        foreach (['context_window' => 'window', 'compact_at_pct' => 'compact_at_pct', 'force_at_pct' => 'force_at_pct', 'context_bar' => 'bar', 'compaction' => 'compaction', 'chat_lines' => 'chat_lines'] as $from => $to) {
            if (array_key_exists($from, $data)) {
                $context[$to] = $data[$from];
            }
        }

        $agent->update(array_intersect_key($data, array_flip(['name', 'lane', 'instructions', 'provider', 'model', 'reasoning', 'runtime'])) + ['context' => $context]);
        $this->record($actor, 'settings.updated', 'Agent settings changed: '.implode(', ', array_keys($data)));
        foreach ($logged as $kind => [$before, $after]) {
            $this->recordChange($actor, $kind, "agent:{$agent->id}", $before, $after, $reason);
        }

        return $agent;
    }

    /**
     * The one list an agent keeps, which is what the list pane shows while it is open. A person sets it, or a blueprint a
     * person chose. Null shows everything.
     */
    public function agentListSet(Actor $actor, Agent $agent, ?string $list): Agent
    {
        $this->ownAgent($agent);
        if ($actor->isAgent()) {
            throw new OperationException('denied', 'A person sets which list an agent keeps.');
        }
        if ($list !== null && ! in_array($list, Agent::LISTS, true)) {
            throw new OperationException('invalid', 'A list is one of: '.implode(', ', Agent::LISTS).'.');
        }
        if ($agent->list() === $list) {
            return $agent;
        }

        $agent->update(['settings' => ['list' => $list] + (array) $agent->settings]);
        $this->record($actor, 'agent.list', "{$agent->name} keeps ".($list ? "the {$list} list" : 'every list'), "agent:{$agent->id}");

        return $agent;
    }

    /**
     * The jobs an agent has, which its Jobs tab lists. A person sets them, or a blueprint a person chose.
     *
     * @param  list<string>  $jobs
     */
    public function agentJobsSet(Actor $actor, Agent $agent, array $jobs): Agent
    {
        $this->ownAgent($agent);
        if ($actor->isAgent()) {
            throw new OperationException('denied', 'A person sets which jobs an agent has.');
        }
        if ($unknown = array_diff($jobs, array_keys(JobCatalog::all()))) {
            throw new OperationException('invalid', 'Unknown jobs: '.implode(', ', $unknown).'.');
        }
        $jobs = array_values(array_unique($jobs));
        $agent->update(['settings' => ['jobs' => $jobs] + (array) $agent->settings]);
        $this->record($actor, 'agent.jobs', "{$agent->name} has the jobs: ".(implode(', ', $jobs) ?: 'none'), "agent:{$agent->id}");

        return $agent;
    }

    /**
     * Point the person's screen at something in this factory: a team conversation (C-1), a work item, a page, a blueprint
     * or a change. It changes nothing but what an open page shows, and only a page that is open within the minute follows.
     *
     * @return array{focus: string, query: string}
     */
    public function uiFocus(Actor $actor, string $target): array
    {
        $target = trim($target);
        $query = match (true) {
            (bool) preg_match('/\AC-(\d+)\z/i', $target, $m) => $this->factory->rooms()->where('number', (int) $m[1])->exists() ? 'open=C-'.$m[1] : null,
            (bool) preg_match('/\Aitem:(\d+)\z/', $target, $m) => $this->factory->workItems()->whereKey((int) $m[1])->exists() ? 'item='.$m[1] : null,
            (bool) preg_match('/\Apage:(\d+)\z/', $target, $m) => $this->factory->pages()->whereKey((int) $m[1])->exists() ? 'page='.$m[1] : null,
            (bool) preg_match('/\Ablueprint:([a-z0-9-]{1,64})(:\d+)?\z/', $target, $m) => $this->blueprintFocus($m[1], isset($m[2]) ? (int) substr($m[2], 1) : null),
            (bool) preg_match('/\Achange:(\d+)\z/', $target, $m) => $actor->agent && ($owned = data_get($actor->agent->settings, 'owns_factory_id')) && FactoryChange::query()->where('factory_id', $owned)->whereKey((int) $m[1])->exists() ? 'change='.$m[1] : null,
            default => throw new OperationException('invalid', 'Focus one of: C-1 (a team conversation), item:12, page:7, blueprint:dev-team or blueprint:dev-team:2, change:40.'),
        };
        $query ?? throw new OperationException('not_found', "There is no {$target} here to show.");

        $this->record($actor, 'ui.focus', "{$actor->name()} showed {$target}", null, ['query' => $query]);

        return ['focus' => $target, 'query' => $query];
    }

    /** The focus query for a blueprint version the meta-factory keeps, or null when there is none. */
    private function blueprintFocus(string $key, ?int $version): ?string
    {
        $found = $this->factory->isMeta() && FactoryBlueprint::query()->where('key', $key)->when($version !== null, fn ($q) => $q->where('version', $version))->exists();

        return $found ? "blueprint={$key}".($version !== null ? "&v={$version}" : '') : null;
    }

    /** A person sets what an agent does in a coding pipeline. Agents cannot, for now. */
    public function agentDutySet(Actor $actor, Agent $agent, string $duty, ?string $reason = null): Agent
    {
        $this->ownAgent($agent);
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a person sets an agent\'s duty.');
        }
        if (! in_array($duty, Agent::DUTIES, true)) {
            throw new OperationException('invalid', 'A duty is one of: '.implode(', ', Agent::DUTIES).'.');
        }
        if ($agent->duty === $duty) {
            return $agent;
        }

        $before = $agent->duty;
        $agent->update(['duty' => $duty]);
        $this->recordChange($actor, 'duty', "agent:{$agent->id}", ['duty' => $before], ['duty' => $duty], $reason);
        $this->record($actor, 'agent.duty', "{$agent->name} is now ".($duty === 'none' ? 'without a pipeline duty' : "the {$duty}"), "agent:{$agent->id}");

        return $agent;
    }

    /**
     * The agents a coding pipeline calls, by duty. It needs exactly one developer and at most one reviewer; the planner and
     * tester are optional, and their steps are skipped when there is none.
     *
     * @return array{planner: ?Agent, developer: Agent, tester: ?Agent, reviewer: ?Agent}
     */
    public function pipelineTeam(): array
    {
        $by = $this->factory->agents()->where('duty', '!=', 'none')->get()->groupBy('duty');
        $one = function (string $duty) use ($by): ?Agent {
            $agents = $by->get($duty, collect());
            if ($agents->count() > 1) {
                throw new OperationException('invalid', "This factory has {$agents->count()} agents with the {$duty} duty. A coding pipeline needs at most one.");
            }

            return $agents->first();
        };

        $developer = $one('developer') ?? throw new OperationException('invalid', 'This factory has no developer. Give one agent the developer duty in Settings, Agent, to run a coding pipeline.');

        return ['planner' => $one('planner'), 'developer' => $developer, 'tester' => $one('tester'), 'reviewer' => $one('reviewer')];
    }

    /**
     * A person switches an agent's tools on and off in Settings, Tools. The change is logged with what was on before.
     *
     * @param  array<int, bool>  $tools  tool id => enabled
     */
    public function agentToolsSet(Actor $actor, Agent $agent, array $tools, ?string $reason = null): void
    {
        $this->ownAgent($agent);
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'An agent changes its team\'s tools with update_team_member.');
        }

        $before = $agent->tools()->wherePivot('enabled', true)->pluck('name')->sort()->values()->all();
        $agent->tools()->sync(array_map(fn (bool $on) => ['enabled' => $on], $tools));
        $after = $agent->tools()->wherePivot('enabled', true)->pluck('name')->sort()->values()->all();

        $before !== $after && $this->recordChange($actor, 'tools', "agent:{$agent->id}", ['enabled' => $before], ['enabled' => $after], $reason);
        $this->record($actor, 'settings.updated', 'Agent tools changed');
    }

    /**
     * Switch whole harnesses off for an agent, as its blueprint says: every agent starts with the core tools, and an agent
     * keeps only the harnesses it works with, so its resources pane shows only those. Tools the blueprint names stay on.
     *
     * @param  array<array-key, mixed>  $keys  harness keys, such as pages or work-items
     * @param  array<array-key, mixed>  $keep  tool names the blueprint switches on for this agent
     */
    public function agentHarnessesOff(Actor $actor, Agent $agent, array $keys, array $keep, string $why): void
    {
        $ids = ToolDefinition::query()->where('approved', true)->whereIn('name', array_diff(ToolRegistry::harnessTools($keys), $keep))->pluck('id', 'name');
        if ($ids->isEmpty()) {
            return;
        }
        if (! $agent->isLead()) {
            $this->teamUpdate($actor, $agent, ['disable_tools' => $ids->keys()->all(), 'reason' => $why]);

            return;
        }
        $on = DB::table('factory_agent_tool')->where('agent_id', $agent->id)->pluck('enabled', 'tool_id')->map(fn ($enabled): bool => (bool) $enabled)->all();
        foreach ($ids as $id) {
            isset($on[$id]) && $on[$id] = false;
        }
        $this->agentToolsSet($actor, $agent, $on, $why);
    }

    /** @return list<array<string, mixed>> the factory's change log, newest first */
    public function changes(int $limit = 100): array
    {
        return array_values(FactoryChange::query()->where('factory_id', $this->factory->id)->latest('id')->limit($limit)->get()
            ->map(fn (FactoryChange $c): array => ['id' => $c->id, 'kind' => $c->kind, 'subject' => $c->subject, 'subject_name' => str_starts_with($c->subject, 'agent:') ? Agent::query()->whereKey((int) substr($c->subject, 6))->value('name') : 'Project',
                'before' => $c->before, 'after' => $c->after, 'reason' => $c->reason, 'decided_by' => $c->decided_by, 'at' => $c->created_at?->toIso8601String()])->all());
    }

    /**
     * Which of the change-logged settings this would change: the prompt, and the model (provider, model, reasoning, runtime).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>}>
     */
    private function settingsChanges(Agent $agent, array $data): array
    {
        $out = [];
        if (array_key_exists('instructions', $data) && (string) $data['instructions'] !== (string) $agent->instructions) {
            $out['prompt'] = [['instructions' => $agent->instructions], ['instructions' => $data['instructions']]];
        }
        $keys = array_intersect(['provider', 'model', 'reasoning', 'runtime'], array_keys($data));
        $before = array_intersect_key($agent->only(['provider', 'model', 'reasoning', 'runtime']), array_flip($keys));
        $after = array_intersect_key($data, array_flip($keys));
        if ($keys !== [] && array_map(fn ($v) => (string) $v, $before) != array_map(fn ($v) => (string) $v, $after)) {
            $out['model'] = [$before, $after];
        }

        return $out;
    }

    /** @param  list<string>  $kinds */
    private function requireReason(Actor $actor, ?string $reason, array $kinds): void
    {
        if ($actor->isAgent() && trim((string) $reason) === '') {
            throw new OperationException('invalid', 'Changing '.implode(' and ', $kinds).' is written in the factory\'s change log, so say why in reason: one line a person can check.');
        }
    }

    /**
     * Append a change to how the factory works to its change log. A person's reason is optional, an agent's is required
     * (the operation asks for it before changing anything).
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function recordChange(Actor $actor, string $kind, string $subject, ?array $before, ?array $after, ?string $reason = null): void
    {
        FactoryChange::query()->create([
            'factory_id' => $this->factory->id, 'kind' => $kind, 'subject' => $subject, 'before' => $before, 'after' => $after,
            'reason' => trim((string) $reason) ?: null, 'decided_by' => $actor->label(), 'user_id' => $actor->user?->id,
        ]);
    }

    private function ownAgent(Agent $agent): void
    {
        if ($agent->factory_id !== $this->factory->id) {
            throw new OperationException('not_found', 'No such agent in this factory.');
        }
    }

    // --- coding tools --------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function codeWrite(Actor $actor, string $path, string $content): array
    {
        $result = $this->copy()->write($path, $content);
        $this->record($actor, 'code.written', ($result['created'] ? 'File created' : 'File replaced')." in the working copy: {$result['path']}");

        return $result + ['note' => 'Written to this factory\'s working copy. The project itself is unchanged until a person takes the work.'];
    }

    /**
     * An agent commits the work in its own worktree, so it can hand over a clean branch without waiting on a person: its own
     * copy only, never a run's (a run is committed when it is packaged), and never the files that usually hold secrets.
     *
     * @return array<string, mixed>
     */
    public function codeCommit(Actor $actor, string $message): array
    {
        $agent = $actor->agent ?? throw new OperationException('denied', 'Only an agent commits its own worktree this way. A person commits in their own checkout.');
        $this->ownAgent($agent);
        if ($this->run) {
            throw new OperationException('invalid', 'A run is committed when it is packaged. Finish the step instead.');
        }
        if (! $agent->worksInOwnCopy()) {
            throw new OperationException('invalid', 'You have no worktree of your own to commit in: that needs the Worktrees harness and a tool that writes code.');
        }
        $message = trim($message);
        if ($message === '' || mb_strlen($message) > 200 || str_contains($message, "\0")) {
            throw new OperationException('invalid', 'Give a one-line commit message of at most 200 characters.');
        }

        $copy = WorkingCopy::forAgent($agent);
        $commit = $copy->commitAll($message) ?? throw new OperationException('invalid', 'Nothing has changed since your last commit, so there is nothing to commit.');
        $this->record($actor, 'code.committed', "{$agent->name} committed ".substr($commit, 0, 7)." on {$copy->currentBranch()}: ".Str::limit($message, 120), "agent:{$agent->id}");

        return ['commit' => substr($commit, 0, 7), 'branch' => $copy->currentBranch(), 'message' => $message];
    }

    /** @return array<string, mixed> */
    public function codeEdit(Actor $actor, string $path, string $old, string $new, bool $all = false): array
    {
        $result = $this->copy()->edit($path, $old, $new, $all);
        $this->record($actor, 'code.edited', "File changed in the working copy: {$result['path']}");

        return $result;
    }

    /**
     * Run a command in the working copy. A command is a model's own text and can do anything a shell can, so an agent
     * needs a person's approval for exactly this command, every time.
     *
     * @return array<string, mixed>
     */
    public function codeRun(Actor $actor, string $command, int $timeout = 120): array
    {
        $command = trim($command);
        if ($command === '') {
            throw new OperationException('invalid', 'Give a command to run.');
        }

        // A command that only reads, inside the agent's own folder and away from its secrets, runs at once: the person asked
        // not to be stopped for those. Anything else waits for their yes to exactly this command.
        $unasked = $actor->isAgent() && CommandExplainer::runsUnasked($command);
        $unasked || $this->requireApproval($actor, 'code.run '.($actor->isAgent() ? $actor->agent->id : 0).' '.sha1($command), 'Run in the working copy: '.Str::limit($command, 400));
        $result = $this->copy()->run($command, $timeout);
        $this->record($actor, 'code.ran', 'Command run in the working copy'.($unasked ? ', without asking because it only reads' : '').' (exit '.($result['exit_code'] ?? 'none').'): '.Str::limit($command, 120));

        return ['command' => $command] + $result;
    }

    // --- checks --------------------------------------------------------------------------------------------

    /**
     * The named commands this project's owner has set, such as setup and test.
     *
     * @return array<string, string>
     */
    public function checks(): array
    {
        $checks = [];
        foreach ((array) $this->factory->project->commands as $name => $command) {
            $command = trim((string) $command);
            $command !== '' && $checks[(string) $name] = $command;
        }

        return $checks;
    }

    /**
     * Set or remove the project's named commands. A name with an empty command is removed, and a name that is not given is left
     * as it is. Only a person changes them, and only an owner is let in by the caller: the owner writing a command is the approval
     * for agents to run exactly that command, in a factory's working copy, without asking each time.
     *
     * @param  array<string, string|null>  $commands
     * @return array<string, string>
     */
    public function checksUpdate(Actor $actor, array $commands, ?string $reason = null): array
    {
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a project owner sets the project\'s commands.');
        }

        $current = $this->checks();
        foreach ($commands as $name => $command) {
            if (! preg_match('/^[a-z][a-z0-9_-]{0,31}$/', (string) $name)) {
                throw new OperationException('invalid', "\"{$name}\" is not a name for a check: use lowercase letters, numbers, - and _.");
            }
            $command = trim((string) $command);
            if ($command === '') {
                unset($current[$name]);

                continue;
            }
            if (mb_strlen($command) > 500 || preg_match('/[\x00-\x1f]/', $command)) {
                throw new OperationException('invalid', "The command for \"{$name}\" must be one line of at most 500 characters.");
            }
            if (substr_count($command, '{arg}') > 1) {
                throw new OperationException('invalid', "The command for \"{$name}\" may have {arg} once at most.");
            }
            $current[$name] = $command;
        }
        if (count($current) > self::MAX_CHECKS) {
            throw new OperationException('invalid', 'A project has at most '.self::MAX_CHECKS.' checks.');
        }
        if (! $this->factory->project->followsFolder() && array_filter($current, fn (string $c): bool => str_starts_with($c, self::CHECKOUT_PREFIX))) {
            throw new OperationException('invalid', 'A checkout: check runs in the project\'s checkout on this machine, and this project has none.');
        }

        $before = $this->checks();
        $this->factory->project->update(['commands' => $current ?: null]);
        $before != $current && $this->recordChange($actor, 'checks', 'project', $before, $current, $reason);
        $this->record($actor, 'checks.updated', 'Project commands set: '.($current === [] ? 'none' : implode(', ', array_map(fn (string $n, string $c): string => "{$n} = {$c}", array_keys($current), $current))));

        return $current;
    }

    /** A project has at most this many checks. */
    public const MAX_CHECKS = 10;

    /** A check whose command starts with this runs in the person's checkout, not in the agent's copy. */
    public const CHECKOUT_PREFIX = 'checkout:';

    /**
     * Run one of the project's named checks in this factory's working copy, or in the person's checkout when the owner marked
     * it checkout:. It needs no approval each time, because the owner wrote the command. What it runs is the working copy, so
     * the code an agent changed runs too: that is why an owner sets these only for a project they trust, and why they are
     * never given to an agent that was not switched on for them.
     *
     * @return array<string, mixed>
     */
    public function checkRun(Actor $actor, string $name, ?string $arg = null): array
    {
        $command = $this->checkCommand($name, $arg);

        // A check the owner marked "checkout:" runs in their own checkout, with its .env; any other runs in the agent's copy.
        $inCheckout = str_starts_with($command, self::CHECKOUT_PREFIX);
        $timeout = (int) config('factory.checks.timeout_seconds');
        $result = $inCheckout ? $this->copy()->runInCheckout(trim(substr($command, strlen(self::CHECKOUT_PREFIX))), $timeout) : $this->copy()->run($command, $timeout);
        $this->record($actor, 'check.ran', "Check {$name} ran".($inCheckout ? ' in the checkout' : '').' (exit '.($result['exit_code'] ?? 'none').($result['timed_out'] ? ', timed out' : '').'): '.Str::limit($command, 120));

        return ['check' => $name, 'command' => $command] + $result;
    }

    /**
     * The lead asks to bring a member's branch into the person's checkout branch (main), and the person approves that exact
     * merge on a card: the branch, its commits and its files. It only fast-forwards: the member's branch must already hold
     * the checkout branch (the member ran sync-main) and be committed, so the code the test check passes on in the member's
     * worktree is exactly what the checkout branch becomes. The checkout must be on that branch with nothing uncommitted.
     * It never pushes. Any refusal leaves the checkout as it was.
     *
     * @return array<string, mixed>
     */
    public function mainMerge(Actor $actor, string $handle): array
    {
        $lead = $actor->agent ?? throw new OperationException('denied', 'A person merges in their own checkout. This is for a lead asking to merge.');
        $this->ownAgent($lead);
        if (! $lead->isLead()) {
            throw new OperationException('denied', 'Only the lead asks to merge a branch into main.');
        }
        $project = $this->factory->project;
        if (! $project->followsFolder()) {
            throw new OperationException('invalid', 'This project has no checkout on this machine to merge into. The person merges the branch where they work.');
        }
        $checkout = (string) $project->local_path;
        $base = Worktrees::base($this->factory) ?? throw new OperationException('invalid', 'The checkout is not on a branch, so there is nothing to merge into.');
        $member = $this->teamFind($handle);
        $copy = WorkingCopy::forAgent($member);
        if (! $member->worksInOwnCopy() || ! $copy->isWorktree()) {
            throw new OperationException('invalid', "{$member->name} has no worktree of this checkout to merge from.");
        }
        if ($copy->status() !== '') {
            throw new OperationException('invalid', "{$member->name} has uncommitted changes. Have it commit with commit_work, then ask again.");
        }
        $git = fn (string $cwd, string ...$args) => Process::path($cwd)->env(['GIT_TERMINAL_PROMPT' => '0'])->timeout(120)->run(['git', ...$args]);
        $tip = trim($git($copy->root, 'rev-parse', 'HEAD')->output());
        $branch = (string) $copy->currentBranch();
        if (! self::holds($copy->root, $tip, $base)) {
            throw new OperationException('invalid', "{$branch} does not have the latest {$base}. Have {$member->name} run the sync-main check and commit, then ask again.");
        }
        $commits = $copy->commitsSince($base);
        if ($commits === []) {
            throw new OperationException('invalid', "{$branch} has nothing that {$base} does not have already.");
        }
        $subjects = array_map(fn (string $id): string => substr($id, 0, 7).' '.trim($git($copy->root, 'log', '-1', '--format=%s', $id)->output()), $commits);
        $files = $copy->filesSince($base);

        $this->requireApproval($actor, "main.merge {$member->id} {$tip}", "Merge {$member->name}'s branch {$branch} into {$base} (".count($commits).' commits, '.count($files).' files)',
            [...$subjects, ...array_map(fn (array $f): string => "{$f['path']} +{$f['insertions']} -{$f['deletions']}", array_slice($files, 0, 40))]);

        // Approved. The checkout and the branch are checked again, because either may have moved since the person said yes.
        if (trim($git($checkout, 'rev-parse', '--abbrev-ref', 'HEAD')->output()) !== $base) {
            throw new OperationException('invalid', "The checkout is no longer on {$base}. Nothing was merged.");
        }
        if (trim($git($checkout, 'status', '--porcelain', '--untracked-files=no')->output()) !== '') {
            throw new OperationException('invalid', 'The checkout has uncommitted changes, so nothing was merged. The person commits or puts them aside first.');
        }
        if (! self::holds($copy->root, $tip, $base)) {
            throw new OperationException('invalid', "{$base} moved since this was approved. Have {$member->name} run sync-main and commit, then ask again.");
        }
        $test = isset($this->checks()['test']) ? $copy->run($this->checkCommand('test'), (int) config('factory.checks.timeout_seconds')) : null;
        if ($test !== null && $test['exit_code'] !== 0) {
            throw new OperationException('invalid', "The test check failed on {$branch} (exit ".($test['exit_code'] ?? 'none')."), so nothing was merged:\n".Str::limit($test['output'], 1500));
        }
        $before = trim($git($checkout, 'rev-parse', 'HEAD')->output());
        $merged = $git($checkout, 'merge', '--ff-only', '--quiet', $tip);
        if (! $merged->successful()) {
            throw new OperationException('invalid', 'The merge did not go through, so nothing changed: '.trim($merged->errorOutput() ?: $merged->output()));
        }
        $this->record($actor, 'main.merged', "{$member->name}'s branch {$branch} merged into {$base} with the person's approval: ".substr($before, 0, 7).' to '.substr($tip, 0, 7), "agent:{$member->id}", ['before' => $before, 'after' => $tip, 'commits' => count($commits)]);

        return [
            'merged' => $branch, 'into' => $base, 'from' => substr($before, 0, 7), 'to' => substr($tip, 0, 7), 'commits' => $subjects,
            'tested' => $test !== null, 'undo' => "git -C {$checkout} reset --keep {$before}",
            'next' => 'Have every member run the sync-main check before new work.',
        ];
    }

    /**
     * Whether a commit already holds a branch, asked of git each time: before the person's yes and again after it, since
     * the branch may move in between.
     *
     * @phpstan-impure
     */
    private static function holds(string $repo, string $commit, string $branch): bool
    {
        return Process::path($repo)->env(['GIT_TERMINAL_PROMPT' => '0'])->timeout(60)->run(['git', 'merge-base', '--is-ancestor', $branch, $commit])->successful();
    }

    /**
     * The exact command a check runs. A command with {arg} needs an argument, such as a test name, and one without
     * refuses any. The argument is a plain word (letters, digits and _ : . / \ -, not starting with -) and is
     * shell-quoted, so it can name a test but never add a command or an option.
     */
    public function checkCommand(string $name, ?string $arg = null): string
    {
        $checks = $this->checks();
        if ($checks === []) {
            throw new OperationException('invalid', 'No checks are set for this project. A project owner sets them in Settings, Commands. Until then, bash runs a command with a person\'s approval.');
        }
        $command = $checks[$name] ?? throw new OperationException('not_found', "No check is called \"{$name}\". The checks are: ".implode(', ', array_keys($checks)).'.');
        $arg = $arg === null || $arg === '' ? null : $arg;

        if (! str_contains($command, '{arg}')) {
            return $arg === null ? $command : throw new OperationException('invalid', "The check \"{$name}\" takes no argument.");
        }
        if ($arg === null) {
            throw new OperationException('invalid', "The check \"{$name}\" needs an argument: {$command}");
        }
        if (! preg_match('/^[A-Za-z0-9_:.\\\\\/][A-Za-z0-9_:.\\\\\/-]{0,119}$/', $arg)) {
            throw new OperationException('invalid', 'An argument is one word of at most 120 letters, digits and _ : . / \\ -, and does not start with -.');
        }

        return str_replace('{arg}', escapeshellarg($arg), $command);
    }

    // --- specs ----------------------------------------------------------------------------------------------

    public const MAX_CRITERIA = 10;

    /**
     * Write a work item's spec: its goal, what it may and may not touch, and the criteria that say when it is done. The
     * criteria are replaced as a whole. A person or an agent may draft; the spec is then a draft until a person approves it.
     *
     * A person who changes a draft an agent wrote may say why. The change and the reason are kept as spec feedback, so the
     * trial can show what the lead keeps getting wrong.
     *
     * @param  array{goal?: string|null, scope?: array{in?: list<string>, out?: list<string>}|null, criteria?: list<array<string, mixed>>}  $spec
     */
    public function specDraft(Actor $actor, WorkItem $item, array $spec, ?string $reason = null): WorkItem
    {
        $this->ownItem($item);
        if ($item->runs()->whereIn('status', ['pending', 'running'])->exists()) {
            throw new OperationException('invalid', 'This work item is running. Change its spec after the run finishes.');
        }

        $goal = trim((string) ($spec['goal'] ?? ''));
        if ($goal === '' || mb_strlen($goal) > 1000) {
            throw new OperationException('invalid', 'Give the goal in one or two sentences, at most 1000 characters.');
        }
        $scope = $this->specScope($spec['scope'] ?? null);
        $criteria = $this->specCriteria($spec['criteria'] ?? []);

        // A person rewriting an agent's draft is what the trial counts as an edited spec.
        $by = $actor->isAgent() ? 'agent' : 'person';
        $editsAgentDraft = $by === 'person' && $item->spec_drafted_by === 'agent' && $item->spec_status !== 'none';
        $before = $editsAgentDraft ? $this->specSnapshot($item) : null;
        $edited = $item->spec_edited || $editsAgentDraft;
        DB::transaction(function () use ($actor, $item, $goal, $scope, $criteria, $by, $edited, $before, $reason) {
            // A new draft, from anyone, answers a send-back.
            $item->update(['goal' => $goal, 'scope' => $scope, 'spec_status' => 'draft', 'spec_approved_by_user_id' => null, 'spec_approved_at' => null, 'spec_opened_at' => $by === 'person' ? ($item->spec_opened_at ?? now()) : $item->spec_opened_at,
                'spec_drafted_by' => $item->spec_drafted_by === 'agent' ? 'agent' : $by, 'spec_drafted_at' => $item->spec_drafted_at ?? now(), 'spec_edited' => $edited, 'spec_sent_back_at' => null]);
            $item->criteria()->delete();
            foreach ($criteria as $i => $criterion) {
                $item->criteria()->create(['position' => $i + 1] + $criterion);
            }
            $after = $before === null ? null : $this->specSnapshot($item);
            if ($before !== null && $after != $before) {
                SpecFeedback::query()->create(['factory_id' => $this->factory->id, 'work_item_id' => $item->id, 'user_id' => $actor->user?->id, 'kind' => 'edit',
                    'note' => trim((string) $reason) ?: null, 'before' => $before, 'after' => $after, 'created_at' => now()]);
            }
        });
        $this->record($actor, 'spec.drafted', "Spec drafted for \"{$item->title}\" with ".count($criteria).' criteria', "work-item:{$item->id}");
        // A spec a person wrote is already theirs; one an agent drafted waits for them.
        $actor->isHuman() || Notifier::notify($this->factory, 'spec', "A spec waits for your approval: {$item->title}", $item->id);

        return $item->refresh();
    }

    /**
     * A person sends an agent's draft back to the lead with a note saying what to change. The lead is asked in a new
     * conversation, given the request, its draft and the note, so it does not depend on an earlier conversation. The spec
     * stays a draft; the lead's next draft_spec answers it. Only a person may, and only for a draft.
     */
    public function specSendBack(Actor $actor, WorkItem $item, string $note): WorkItem
    {
        $this->ownItem($item);
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a person can send a spec back.');
        }
        if ($item->spec_status !== 'draft') {
            throw new OperationException('invalid', $item->spec_status === 'ready' ? 'This spec is approved. Reopen it first.' : 'This work item has no spec to send back.');
        }
        $note = trim($note);
        if (mb_strlen($note) < 3 || mb_strlen($note) > 2000) {
            throw new OperationException('invalid', 'Say what the lead should change, in at most 2000 characters.');
        }
        $lead = $this->factory->lead() ?? throw new OperationException('invalid', 'This factory has no lead to redraft the spec.');

        // Recorded before the lead is asked: on a sync queue its new draft lands at once, and that draft ends the send-back.
        $before = $this->specSnapshot($item);
        $feedback = SpecFeedback::query()->create(['factory_id' => $this->factory->id, 'work_item_id' => $item->id, 'user_id' => $actor->user?->id, 'kind' => 'send_back',
            'note' => $note, 'before' => $before, 'after' => null, 'created_at' => now()]);
        $item->update(['spec_sent_back_at' => now(), 'spec_opened_at' => $item->spec_opened_at ?? now()]);

        $draft = collect($before['criteria'])->map(fn (array $c, int $i) => ($i + 1).'. '.$c['text'])->implode("\n");
        try {
            $conversation = $this->conversationStart($actor, $lead);
            $this->conversationSend($actor, $conversation, "Redraft the spec for work item {$item->id} with draft_spec. Do not start the work. {$actor->label()} sent your draft back with this note:\n\n{$note}\n\n"
                ."The request, in the person's words:\n\n".($item->description ?: $item->title)."\n\nYour draft's goal: {$before['goal']}\nYour draft's criteria:\n{$draft}");
        } catch (OperationException $e) {
            $feedback->delete();
            $item->update(['spec_sent_back_at' => null]);

            throw $e;
        }
        $this->record($actor, 'spec.sent_back', "Spec sent back to {$lead->name} for \"{$item->title}\": ".Str::limit($note, 120), "work-item:{$item->id}");

        return $item->refresh();
    }

    /** @return array{goal: string, scope: mixed, criteria: list<array{text: string, kind: string, check_name: ?string, check_arg: ?string, files: list<string>}>} */
    private function specSnapshot(WorkItem $item): array
    {
        return [
            'goal' => (string) $item->goal, 'scope' => $item->scope,
            'criteria' => array_values($item->criteria()->orderBy('position')->get()->map(fn ($c) => ['text' => (string) $c->text, 'kind' => (string) $c->kind, 'check_name' => $c->check_name, 'check_arg' => $c->check_arg, 'files' => (array) $c->files])->all()),
        ];
    }

    /** A person approves a drafted spec, which lets the work item run against it. */
    public function specApprove(Actor $actor, WorkItem $item): WorkItem
    {
        $this->ownItem($item);
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a person can approve a spec.');
        }
        if ($item->spec_status !== 'draft') {
            throw new OperationException('invalid', $item->spec_status === 'ready' ? 'This spec is already approved.' : 'This work item has no spec to approve yet.');
        }

        $item->update(['spec_status' => 'ready', 'spec_approved_by_user_id' => $actor->user?->id, 'spec_approved_at' => now()]);
        $this->record($actor, 'spec.approved', "Spec approved for \"{$item->title}\"", "work-item:{$item->id}");

        return $item;
    }

    /** A person sends an approved spec back to draft. The criteria lose any result they had. */
    public function specReopen(Actor $actor, WorkItem $item): WorkItem
    {
        $this->ownItem($item);
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a person can reopen a spec.');
        }
        if ($item->spec_status === 'none') {
            throw new OperationException('invalid', 'This work item has no spec.');
        }

        DB::transaction(function () use ($item) {
            $item->update(['spec_status' => 'draft', 'spec_approved_by_user_id' => null, 'spec_approved_at' => null]);
            $item->criteria()->update(['status' => 'unknown', 'detail' => null, 'evaluated_at' => null]);
        });
        $this->record($actor, 'spec.reopened', "Spec reopened for \"{$item->title}\"", "work-item:{$item->id}");

        return $item;
    }

    /**
     * Grade a run against its work item's criteria. Check criteria run their check; evidence criteria pass when every named
     * file was read or changed by the run's tool calls or is changed in the working copy. Review criteria are left to a
     * person or the reviewer. Only the system calls this.
     *
     * @return array{passed: int, failed: int, unknown: int}
     */
    public function criteriaEvaluate(WorkItem $item, WorkflowRun $run): array
    {
        $this->ownItem($item);
        $touched = null;
        $inRun = $this->inRun($run);

        foreach ($item->criteria()->get() as $criterion) {
            if ($criterion->kind === 'check') {
                try {
                    $result = $inRun->checkRun(Actor::system(), (string) $criterion->check_name, $criterion->check_arg);
                    $pass = $result['exit_code'] === 0;
                    $tail = implode("\n", array_slice(explode("\n", (string) $result['output']), -60));
                    $detail = 'exit '.($result['exit_code'] ?? 'none').($result['timed_out'] ? ' (timed out)' : '')."\n".$tail;
                } catch (OperationException $e) {
                    [$pass, $detail] = [false, $e->getMessage()];
                }
                $criterion->update(['status' => $pass ? 'pass' : 'fail', 'detail' => $detail, 'evaluated_at' => now()]);
            } elseif ($criterion->kind === 'evidence') {
                $touched ??= $inRun->runTouchedFiles($run);
                $missing = array_values(array_diff((array) $criterion->files, $touched));
                $criterion->update(['status' => $missing === [] ? 'pass' : 'fail', 'detail' => $missing === [] ? 'Every file was read or changed.' : 'Not read or changed: '.implode(', ', $missing), 'evaluated_at' => now()]);
            }
        }

        $statuses = $item->criteria()->pluck('status');
        $summary = ['passed' => $statuses->filter(fn ($s) => $s === 'pass')->count(), 'failed' => $statuses->filter(fn ($s) => $s === 'fail')->count(), 'unknown' => $statuses->filter(fn ($s) => $s === 'unknown')->count()];
        $this->record(Actor::system(), 'criteria.evaluated', "Run {$run->id} graded: {$summary['passed']} passed, {$summary['failed']} failed, {$summary['unknown']} to judge", "work-item:{$item->id}");

        return $summary;
    }

    /** A person, or the reviewer through its tool, judges one review criterion. Check and evidence criteria are graded by running them. */
    public function criterionJudge(Actor $actor, Criterion $criterion, bool $pass, string $reason): Criterion
    {
        $item = $criterion->workItem;
        $this->ownItem($item);
        if ($actor->kind === 'system') {
            throw new OperationException('denied', 'A review criterion is judged by a person or the reviewer.');
        }
        if ($criterion->kind !== 'review') {
            throw new OperationException('invalid', 'Only a review criterion is judged. A check or evidence criterion is graded by running it.');
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 2000) {
            throw new OperationException('invalid', 'Give the reason for the judgment, at most 2000 characters.');
        }

        $criterion->update(['status' => $pass ? 'pass' : 'fail', 'detail' => $reason, 'evaluated_at' => now()]);
        $this->record($actor, 'criterion.judged', "Criterion {$criterion->position} of \"{$item->title}\" judged ".($pass ? 'pass' : 'fail'), "work-item:{$item->id}");

        return $criterion;
    }

    private function ownItem(WorkItem $item): void
    {
        if ($item->factory_id !== $this->factory->id) {
            throw new OperationException('not_found', 'No such work item in this factory.');
        }
    }

    /**
     * @param  mixed  $scope
     * @return array{in: list<string>, out: list<string>}|null
     */
    private function specScope($scope): ?array
    {
        if ($scope === null || $scope === []) {
            return null;
        }
        if (! is_array($scope)) {
            throw new OperationException('invalid', 'Scope is {"in": [...], "out": [...]}.');
        }
        $clean = fn (mixed $list): array => array_values(array_filter(array_map(fn (mixed $v): string => Str::limit(trim((string) $v), 300, ''), (array) $list), fn (string $v) => $v !== ''));
        $in = $clean($scope['in'] ?? []);
        $out = $clean($scope['out'] ?? []);
        if (count($in) > 30 || count($out) > 30) {
            throw new OperationException('invalid', 'Scope lists at most 30 entries each.');
        }

        return $in === [] && $out === [] ? null : ['in' => $in, 'out' => $out];
    }

    /**
     * @param  mixed  $criteria
     * @return list<array<string, mixed>>
     */
    private function specCriteria($criteria): array
    {
        if (! is_array($criteria) || count($criteria) < 1 || count($criteria) > self::MAX_CRITERIA) {
            throw new OperationException('invalid', 'A spec has 1 to '.self::MAX_CRITERIA.' criteria.');
        }

        $checks = $this->checks();
        $out = [];
        foreach (array_values($criteria) as $i => $c) {
            $n = $i + 1;
            $text = trim((string) ($c['text'] ?? ''));
            $kind = (string) ($c['kind'] ?? '');
            if ($text === '' || mb_strlen($text) > 500) {
                throw new OperationException('invalid', "Criterion {$n} needs its text, at most 500 characters.");
            }
            if (! in_array($kind, Criterion::KINDS, true)) {
                throw new OperationException('invalid', "Criterion {$n} has kind check, review or evidence.");
            }
            $row = ['text' => $text, 'kind' => $kind, 'check_name' => null, 'check_arg' => null, 'files' => null];

            if ($kind === 'check') {
                $name = (string) ($c['check_name'] ?? '');
                if (! isset($checks[$name])) {
                    throw new OperationException('invalid', "Criterion {$n} names check \"{$name}\", which this project does not have. The checks are: ".($checks === [] ? 'none' : implode(', ', array_keys($checks))).'.');
                }
                $arg = isset($c['check_arg']) && $c['check_arg'] !== '' ? (string) $c['check_arg'] : null;
                $this->checkCommand($name, $arg);
                $row = ['check_name' => $name, 'check_arg' => $arg] + $row;
            }
            if ($kind === 'evidence') {
                $files = array_values(array_unique(array_map(fn (mixed $f): string => self::relativePath((string) $f, $n), (array) ($c['files'] ?? []))));
                if ($files === [] || count($files) > 20) {
                    throw new OperationException('invalid', "Criterion {$n} lists 1 to 20 files.");
                }
                $row['files'] = $files;
            }
            $out[] = $row;
        }

        if ($checks !== [] && ! in_array('check', array_column($out, 'kind'), true)) {
            throw new OperationException('invalid', 'This project has checks, so at least one criterion must be a check: '.implode(', ', array_keys($checks)).'.');
        }

        return $out;
    }

    private static function relativePath(string $path, int $n): string
    {
        $path = trim(str_replace('\\', '/', $path));
        $path = (string) preg_replace('#^(\./)+#', '', $path);
        if ($path === '' || str_starts_with($path, '/') || preg_match('#(^|/)\.\.(/|$)#', $path) || preg_match('#(^|/)\.git(/|$)#', $path) || mb_strlen($path) > 300) {
            throw new OperationException('invalid', "Criterion {$n} names \"{$path}\": give a path inside the project, such as app/Models/Order.php.");
        }

        return $path;
    }

    /**
     * Files a run read or changed: the paths in its file tool calls, and what is changed in the working copy.
     *
     * @return list<string>
     */
    private function runTouchedFiles(WorkflowRun $run): array
    {
        $paths = [];
        $calls = ToolCall::query()->whereIn('step_run_id', $run->steps()->pluck('id'))->whereIn('tool', ['read_file', 'write_file', 'edit_file'])->where('status', 'completed')->get(['input']);
        foreach ($calls as $call) {
            $input = (array) $call->input;
            $paths[] = $input['path'] ?? null;
            foreach ((array) ($input['files'] ?? []) as $file) {
                $paths[] = is_array($file) ? ($file['path'] ?? null) : null;
            }
        }
        foreach (explode("\n", $this->copy()->status()) as $line) {
            $paths[] = trim((string) preg_replace('/^.. /', '', $line));
        }

        return array_values(array_unique(array_filter(array_map(fn (mixed $p): string => (string) preg_replace('#^(\./)+#', '', trim((string) $p)), $paths))));
    }

    // --- change sets ----------------------------------------------------------------------------------------

    /**
     * Package a run's change for a person: one commit in its own copy, its patch on the private disk, the criteria and the
     * reviewer's findings as they are now, and the work item in review. Files outside a path-like scope, and files that
     * usually hold secrets, are recorded as a failed criterion; secrets never go into the patch. A change over the size
     * limit is still packaged, flagged as too large. Only the system calls this, as the pipeline's last step.
     *
     * @return array{outcome: string, change_set_id: int, files_changed: int, too_large: bool, out_of_scope: list<string>}
     */
    public function changeSetPackage(WorkflowRun $run): array
    {
        $item = $run->workItem;
        $this->ownItem($item);
        $copy = WorkingCopy::forRun($run);
        $base = (string) $run->base_commit;

        $diff = $copy->diff($base);
        $paths = array_column($diff['files'], 'path');
        $outOfScope = self::outsideScope($paths, (array) ($item->scope['in'] ?? []));
        $secrets = array_values(array_filter(array_map('trim', explode("\n", $copy->status())), fn (string $line) => $line !== '' && preg_match('/(^|\/)(\.env(\..+)?|.*\.(pem|key|p12|pfx)|id_rsa.*|id_ed25519.*|auth\.json|\.npmrc|\.netrc)$/', (string) preg_replace('/^.. /', '', $line)) && ! preg_match('/\.env\.(example|sample|dist)$/', $line)));

        $commit = $copy->commitAll(Str::limit($item->title, 72, '')."\n\n".trim((string) $item->goal)."\n\nWork item #{$item->id}, run {$run->id}.");
        $patchPath = null;
        if ($commit) {
            $patchPath = "factory/change-sets/{$this->factory->id}/run-{$run->id}.patch";
            Storage::disk('local')->put($patchPath, $copy->patch($base));
        }

        $criteria = $item->criteria()->get()->map(fn (Criterion $c) => ['position' => $c->position, 'text' => $c->text, 'kind' => $c->kind, 'status' => $c->status, 'detail' => $c->detail === null ? null : Str::limit($c->detail, 2000)])->all();
        if ($outOfScope !== [] || $secrets !== []) {
            $criteria[] = ['position' => count($criteria) + 1, 'text' => 'The change stays inside the scope and holds no secret files', 'kind' => 'scope', 'status' => 'fail',
                'detail' => trim(($outOfScope ? 'Outside the scope: '.implode(', ', $outOfScope)."\n" : '').($secrets ? 'Left out because they usually hold secrets: '.implode(', ', $secrets) : ''))];
        }

        if ($limit = data_get($run->definition, 'limit')) {
            $criteria[] = ['position' => count($criteria) + 1, 'text' => 'The run finished within its limits', 'kind' => 'limit', 'status' => 'fail', 'detail' => "Stopped by its {$limit} limit before it finished, so this is the change as it stood."];
        }

        $review = $run->steps()->where('status', 'completed')->where('step_key', 'like', 'review%')->orderByDesc('id')->first();
        $mustFix = $review ? (array) data_get($review->output, 'must_fix', []) : [];
        $failed = collect($criteria)->contains(fn (array $c) => $c['status'] === 'fail') || $mustFix !== [];
        $changed = $diff['insertions'] + $diff['deletions'];

        $set = DB::transaction(function () use ($run, $item, $base, $copy, $commit, $patchPath, $diff, $changed, $criteria, $review) {
            ChangeSet::query()->where('work_item_id', $item->id)->where('status', 'pending_review')->update(['status' => 'superseded']);
            $set = ChangeSet::query()->create([
                'factory_id' => $this->factory->id, 'work_item_id' => $item->id, 'workflow_run_id' => $run->id,
                'base_commit' => $base, 'branch' => $copy->branch, 'commit' => $commit, 'patch_path' => $patchPath,
                'files_changed' => count($diff['files']), 'insertions' => $diff['insertions'], 'deletions' => $diff['deletions'],
                'too_large' => $changed > (int) config('factory.pipeline.max_diff_lines'), 'files' => $diff['files'],
                'criteria_summary' => $criteria, 'review_findings' => $review ? (string) data_get($review->output, 'text') : null,
            ]);
            $item->update(['status' => 'in_review']);

            return $set;
        });
        Notifier::notify($this->factory, 'review', "A change waits for your review: {$item->title}".($failed ? ' (with failures)' : ''), $item->id);
        $this->record(Actor::system(), 'change-set.packaged', "Change set for \"{$item->title}\" is waiting for review: ".count($diff['files']).' files, +'.$diff['insertions'].' -'.$diff['deletions'].($failed ? ', with failures' : ''), "work-item:{$item->id}");

        return ['outcome' => $failed ? 'completed_with_failures' : 'completed', 'change_set_id' => $set->id, 'files_changed' => count($diff['files']), 'too_large' => $set->too_large, 'out_of_scope' => $outOfScope];
    }

    /**
     * A person accepts or rejects a change set. A rejection needs the reason. The work item records the outcome, which is
     * how the trial counts what was accepted. Only a pending change set can be decided, once.
     */
    public const REJECT_CATEGORIES = ['wrong-goal', 'wrong-approach', 'broken', 'incomplete', 'too-large', 'other'];

    public function changeSetDecide(Actor $actor, ChangeSet $set, bool $accept, ?string $reason = null, ?string $category = null, ?int $estimateMinutes = null): ChangeSet
    {
        $item = $set->workItem;
        $this->ownItem($item);
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a person accepts or rejects a change.');
        }
        $reason = trim((string) $reason);
        if (! $accept && $reason === '') {
            throw new OperationException('invalid', 'Say why the change is rejected.');
        }
        if (! $accept && ! in_array($category, self::REJECT_CATEGORIES, true)) {
            throw new OperationException('invalid', 'Pick what was wrong: '.implode(', ', self::REJECT_CATEGORIES).'.');
        }
        if ($accept && $estimateMinutes !== null && ($estimateMinutes < 1 || $estimateMinutes > 10000)) {
            throw new OperationException('invalid', 'Give the minutes it would have taken by hand, from 1 to 10000.');
        }
        if (mb_strlen($reason) > 2000) {
            throw new OperationException('invalid', 'Keep the reason under 2000 characters.');
        }

        $status = $accept ? 'accepted' : 'rejected';
        $claimed = DB::transaction(function () use ($actor, $set, $item, $status, $reason, $accept, $category, $estimateMinutes) {
            $claimed = ChangeSet::query()->whereKey($set->id)->where('status', 'pending_review')
                ->update(['status' => $status, 'decided_by_user_id' => $actor->user?->id, 'decided_at' => now(), 'decision_reason' => $reason ?: null,
                    'reject_category' => $accept ? null : $category, 'manual_estimate_minutes' => $accept ? $estimateMinutes : null, 'review_opened_at' => DB::raw('COALESCE(review_opened_at, CURRENT_TIMESTAMP)')]);
            $claimed === 1 && $item->update(['status' => 'completed', 'outcome' => $status, 'outcome_reason' => $reason ?: null, 'outcome_at' => now()]);

            return $claimed;
        });
        if ($claimed !== 1) {
            throw new OperationException('invalid', 'This change was already decided or replaced by a newer one.');
        }

        // The review showed what the run assumed without the person. Accepting the change accepts those assumptions, so a
        // question nobody answered does not stay open after the work it was about is done.
        if ($accept) {
            $open = $this->factory->decisions()->where('workflow_run_id', $set->workflow_run_id)->where('status', 'pending')->whereNotNull('assumed')->get();
            foreach ($open as $decision) {
                Decision::query()->whereKey($decision->id)->where('status', 'pending')->update([
                    'status' => 'answered', 'answer' => $decision->assumed, 'answered_by_user_id' => $actor->user?->id, 'answered_at' => now(),
                ]);
                $this->record($actor, 'decision.answered', "Question {$decision->id} settled as assumed by accepting the change", "decision:{$decision->id}");
            }
        }

        $this->record($actor, 'change-set.'.$status, "Change for \"{$item->title}\" {$status}".($reason ? ": {$reason}" : ''), "work-item:{$item->id}");
        // A change that builds a template change for the meta-factory moves that job on.
        TemplateChanges::workItemDecided($item->refresh());

        return $set->refresh();
    }

    /** A person first looks at a change waiting for them. The trial measures review time from here to the decision. */
    public function changeSetOpened(Actor $actor, ChangeSet $set): void
    {
        $actor->isHuman() && $set->status === 'pending_review' && ChangeSet::query()->whereKey($set->id)->whereNull('review_opened_at')->update(['review_opened_at' => now()]);
    }

    /**
     * A person sends a change back with a note: the pending change set is set aside, the note is added to the work item's
     * description, and a new run starts from the same approved spec.
     */
    public function changeSetRetry(Actor $actor, ChangeSet $set, string $note): ChangeSet
    {
        $item = $set->workItem;
        $this->ownItem($item);
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a person sends a change back.');
        }
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 2000) {
            throw new OperationException('invalid', 'Give a note of up to 2000 characters saying what to do differently.');
        }

        $claimed = ChangeSet::query()->whereKey($set->id)->where('status', 'pending_review')->update(['status' => 'superseded', 'decided_by_user_id' => $actor->user?->id, 'decided_at' => now(), 'decision_reason' => "Retried: {$note}"]);
        if ($claimed !== 1) {
            throw new OperationException('invalid', 'This change was already decided or replaced by a newer one.');
        }
        $item->update(['description' => trim((string) $item->description)."\n\nNote from {$actor->name()} after run {$set->workflow_run_id}: {$note}", 'status' => 'pending']);
        $this->record($actor, 'change-set.retried', "Change for \"{$item->title}\" sent back: {$note}", "work-item:{$item->id}");

        return $set->refresh();
    }

    /**
     * Changed files outside the scope's paths. Only entries that look like paths (no spaces) count; a scope written in
     * words cannot be checked this way, so it is not.
     *
     * @param  list<string>  $paths
     * @param  list<string>  $scope
     * @return list<string>
     */
    private static function outsideScope(array $paths, array $scope): array
    {
        $prefixes = array_values(array_filter(array_map(fn (mixed $s): string => trim((string) $s, " /\t"), $scope), fn (string $s) => $s !== '' && ! str_contains($s, ' ')));
        if ($prefixes === []) {
            return [];
        }

        return array_values(array_filter($paths, fn (string $path) => ! collect($prefixes)->contains(fn (string $p) => $path === $p || str_starts_with($path, $p.'/'))));
    }

    // --- pull requests -------------------------------------------------------------------------------------

    /**
     * A person opens a draft GitHub pull request from a member's worktree branch: what the member has not committed is
     * committed to its branch, the branch is pushed, and the pull request targets the person's current branch. Only a
     * person does this, since it is the step where work leaves the factory.
     *
     * @return array{number: int, url: string}
     */
    public function pullRequestOpen(Actor $actor, Agent $member): array
    {
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a person opens a pull request.');
        }
        if ($member->factory_id !== $this->factory->id) {
            throw new OperationException('not_found', 'No such agent in this factory.');
        }
        $project = $this->factory->project;
        if (! $project->followsFolder() || ! $member->worksInOwnCopy()) {
            throw new OperationException('invalid', "{$member->name} has no worktree of your checkout to open a pull request from.");
        }
        $copy = WorkingCopy::forAgent($member);
        $branch = $copy->exists() ? $copy->currentBranch() : null;
        if ($branch === null) {
            throw new OperationException('invalid', "{$member->name} has not written anything yet.");
        }
        if ($open = PullRequests::forBranch($this->factory, $branch)) {
            throw new OperationException('invalid', "{$branch} already has pull request #{$open['number']}: {$open['url']}");
        }
        $checkout = (string) $project->local_path;
        $base = trim(Process::path($checkout)->run(['git', 'rev-parse', '--abbrev-ref', 'HEAD'])->output());
        if ($base === '' || $base === 'HEAD' || $base === $branch) {
            throw new OperationException('invalid', 'Your checkout is not on a branch a pull request can target.');
        }

        $copy->commitAll("{$member->name}: work from the factory");
        $commits = array_values(array_filter(explode("\n", trim(Process::path($copy->root)->run(['git', 'log', '--format=%s', "{$base}..HEAD"])->output()))));
        if ($commits === []) {
            throw new OperationException('invalid', "{$branch} has nothing that is not already on {$base}.");
        }
        $files = $copy->filesSince($base);
        $title = count($commits) === 1 && ! str_ends_with($commits[0], 'work from the factory') ? $commits[0] : "{$member->name}: {$branch}";
        $body = "Work by {$member->name} in the factory, opened as a draft by {$actor->label()} for review.\n\n"
            .implode("\n", array_map(fn (array $f) => "- `{$f['path']}` +{$f['insertions']} -{$f['deletions']}", $files));

        $github = app(GitHub::class);
        $github->push($checkout, $copy->root, $branch);
        $pr = $github->open($checkout, $branch, $base, $title, $body);
        $this->record($actor, 'pull-request.opened', "Opened pull request #{$pr['number']} from {$branch} into {$base}", "agent:{$member->id}", $pr + ['branch' => $branch, 'base' => $base]);

        return $pr;
    }

    // --- preferences ---------------------------------------------------------------------------------------

    /** @return Collection<int, Preference> */
    public function preferences()
    {
        return Preference::query()->where('factory_id', $this->factory->id)->orderBy('id')->get();
    }

    public function preferenceFind(int $id): Preference
    {
        return Preference::query()->where('factory_id', $this->factory->id)->find($id) ?? throw new OperationException('not_found', 'No such preference in this factory. Call read_user_preferences to see the ids.');
    }

    public function preferenceCreate(Actor $actor, string $text): Preference
    {
        if (Preference::query()->where('factory_id', $this->factory->id)->count() >= self::MAX_PREFERENCES) {
            throw new OperationException('denied', 'A factory keeps at most '.self::MAX_PREFERENCES.' preferences. Remove or rewrite one first.');
        }

        $preference = Preference::query()->create(['factory_id' => $this->factory->id, 'text' => trim($text), 'created_by' => $actor->name()]);
        $this->record($actor, 'preference.created', 'Preference written down: '.Str::limit($preference->text, 80));

        return $preference;
    }

    public function preferenceUpdate(Actor $actor, Preference $preference, string $text): Preference
    {
        $preference->update(['text' => trim($text)]);
        $this->record($actor, 'preference.updated', 'Preference rewritten: '.Str::limit($preference->text, 80));

        return $preference;
    }

    public function preferenceDelete(Actor $actor, Preference $preference): void
    {
        $preference->delete();
        $this->record($actor, 'preference.deleted', 'Preference removed: '.Str::limit($preference->text, 80));
    }

    /** Every agent is told the preferences, so the cap keeps them from crowding out the work. */
    public const MAX_PREFERENCES = 30;

    // --- compaction ----------------------------------------------------------------------------------------

    /**
     * A person asks for the older messages of a conversation to be summarized now. Returns false when there is nothing
     * to summarize yet. It runs while the conversation is idle, so it cannot cut into an answer.
     */
    public function conversationCompact(Actor $actor, Conversation $conversation): bool
    {
        if ($conversation->factory_id !== $this->factory->id) {
            throw new OperationException('not_found', 'No such conversation in this factory.');
        }
        if (in_array($conversation->turn_status, ['thinking', 'stopping'], true)) {
            throw new OperationException('invalid', 'The agent is still answering here. Compact it after the answer.');
        }

        $done = app(Compaction::class)->compact($conversation);
        $done && $this->record($actor, 'conversation.compacted', 'Older messages were summarized to make room', "conversation:{$conversation->id}");

        return $done;
    }

    // --- theme ---------------------------------------------------------------------------------------------

    public const THEMES = ['default', 'midnight', 'deep-ocean', 'neon-blue', 'light-green', 'sunset', 'forest'];

    /**
     * A theme belongs to one agent, so a person can tell at a glance which agent they are on. A person sets it for the
     * agent they have open, and an agent sets its own. With no agent it is the factory's theme, which an agent that has
     * none of its own shows.
     */
    public function themeSet(Actor $actor, string $theme, ?Agent $agent = null): void
    {
        if (! in_array($theme, self::THEMES, true)) {
            throw new OperationException('invalid', 'Unknown theme. Use one of: '.implode(', ', self::THEMES).'.');
        }

        $agent ??= $actor->agent;
        if (! $agent) {
            $this->factory->update(['settings' => ['theme' => $theme] + (array) $this->factory->settings]);
            $this->record($actor, 'settings.updated', "Theme changed to {$theme}");

            return;
        }

        $this->ownAgent($agent);
        $agent->update(['theme' => $theme]);
        $this->record($actor, 'settings.updated', "Theme of {$agent->name} changed to {$theme}", "agent:{$agent->id}");
    }

    public function theme(?Agent $agent = null): string
    {
        return (string) ($agent?->theme ?: data_get($this->factory->settings, 'theme', 'default'));
    }

    // --- subagents -----------------------------------------------------------------------------------------

    /**
     * Start a one-off agent run for a single task. It is queued and returns at once: the caller never waits for it.
     * The limits are clamped to the configured ceilings. An agent can only hand down tools it has itself.
     *
     * @param  array<string, mixed>  $data  prompt (required), and optionally tools, instructions, model, max_tool_calls, timeout_seconds, conversation_id, user_id
     */
    public function subagentSpawn(Actor $actor, array $data): SubagentRun
    {
        $limits = config('factory.subagents');
        $tools = array_values(array_unique($data['tools'] ?? []));
        // With no tools a subagent can only talk, and a model asked to do something it has no tool for can invent the result.
        if ($tools === []) {
            throw new OperationException('invalid', 'A subagent needs at least one tool, otherwise it cannot do real work and may make up an answer.');
        }
        $allowed = $this->spawnableTools($actor);
        if (in_array('delegate_task', $tools, true)) {
            throw new OperationException('invalid', 'A subagent cannot spawn subagents.');
        }
        // A scheduled job outlives the run and would run with the parent's full tools and none of the subagent's limits.
        if (in_array('create_cron_job', $tools, true)) {
            throw new OperationException('invalid', 'A subagent cannot create scheduled jobs.');
        }
        if ($unknown = array_diff($tools, $allowed)) {
            throw new OperationException('invalid', 'Tools not available to hand down: '.implode(', ', $unknown).'.');
        }

        $maxCalls = min(max(1, (int) ($data['max_tool_calls'] ?? $limits['max_tool_calls'])), $limits['max_tool_calls']);
        $seconds = min(max(1, (int) ($data['timeout_seconds'] ?? $limits['timeout_seconds'])), $limits['timeout_seconds']);

        // Count and create under a lock on the factory row, so two spawns cannot both take the last slot.
        $run = DB::transaction(function () use ($actor, $data, $tools, $maxCalls, $seconds, $limits) {
            FactoryInstance::query()->whereKey($this->factory->id)->lockForUpdate()->first();
            if ($this->factory->subagentRuns()->whereIn('status', SubagentRun::ACTIVE)->count() >= $limits['max_concurrent']) {
                throw new OperationException('denied', "At most {$limits['max_concurrent']} subagents can run at once in a factory.");
            }

            return $this->factory->subagentRuns()->create([
                'parent_agent_id' => $actor->agent?->id, 'spawned_by' => $actor->label(),
                'conversation_id' => $data['conversation_id'] ?? null, 'user_id' => $data['user_id'] ?? null,
                'prompt' => $data['prompt'], 'instructions' => $data['instructions'] ?? null, 'model' => $data['model'] ?? null,
                'tools' => $tools, 'max_tool_calls' => $maxCalls, 'timeout_seconds' => $seconds, 'status' => 'pending',
            ]);
        });
        $this->record($actor, 'subagent.spawned', 'Subagent '.$run->id.' created: '.str($run->prompt)->limit(80), "subagent:{$run->id}");
        RunSubagent::dispatch($run->id);

        return $run;
    }

    public function subagentFind(int $id): SubagentRun
    {
        return $this->factory->subagentRuns()->find($id) ?? throw new OperationException('not_found', 'No such subagent run in this factory.');
    }

    /** Stop a run that has not finished. A running one stops at its next tool call, because the executor sees the new status. */
    public function subagentCancel(Actor $actor, SubagentRun $run): SubagentRun
    {
        $this->subagentFind($run->id);

        $claimed = SubagentRun::query()->whereKey($run->id)->whereIn('status', SubagentRun::ACTIVE)->update(['status' => 'cancelled', 'finished_at' => now(), 'updated_at' => now()]);
        if ($claimed !== 1) {
            throw new OperationException('invalid', 'This subagent run already finished.');
        }

        $this->record($actor, 'subagent.cancelled', "Subagent {$run->id} cancelled", "subagent:{$run->id}");

        return $run->refresh();
    }

    /** @return Collection<int, SubagentRun> */
    public function subagentList(int $limit = 50)
    {
        return $this->factory->subagentRuns()->withCount('toolCalls')->latest('id')->limit($limit)->get();
    }

    /**
     * Tool names this actor may hand to a subagent. An agent: its own enabled, approved tools. A person or the system: every approved tool.
     *
     * @return list<string>
     */
    private function spawnableTools(Actor $actor): array
    {
        if ($actor->isAgent()) {
            return array_values($actor->agent->tools()->wherePivot('enabled', true)->where('factory_tools.approved', true)->pluck('factory_tools.name')->map(fn (mixed $name): string => (string) $name)->all());
        }

        return array_values(ToolDefinition::query()->where('approved', true)->pluck('name')->map(fn (mixed $name): string => (string) $name)->all());
    }

    // --- scheduled jobs ------------------------------------------------------------------------------------

    /** @param array<string, mixed> $data  name, schedule, prompt, optional enabled */
    public function cronCreate(Actor $actor, array $data): CronJob
    {
        $this->assertSchedule($data['schedule']);

        if ($opens = $this->cronCreateOpensAt($actor)) {
            throw new OperationException('denied', 'Agents may create '.max(1, (int) config('factory.cron.agent_creates_per_hour'))." scheduled jobs per hour and you have used them all. The next one can be created at {$opens->format('H:i')} UTC. Deleting a job does not free a place. Do not try again before then: tell the person the time.");
        }

        $job = $this->factory->cronJobs()->create($data);
        $this->record($actor, 'cron.created', "Scheduled job \"{$job->name}\" created", "cron:{$job->id}");

        return $job;
    }

    /**
     * When an agent that has used its creates for the hour may create a scheduled job again, or null when it may now.
     * The limit counts jobs created, not jobs that exist, so the place that opens first is the one taken by the oldest
     * of its latest creates, an hour after it. The time is rounded up to the minute, so that minute is always safe.
     */
    public function cronCreateOpensAt(Actor $actor): ?Carbon
    {
        if (! $actor->isAgent()) {
            return null;
        }

        $oldest = $this->factory->events()->where('kind', 'cron.created')->where('actor', $actor->label())->where('created_at', '>', now()->subHour())
            ->orderByDesc('created_at')->orderByDesc('id')->skip(max(1, (int) config('factory.cron.agent_creates_per_hour')) - 1)->value('created_at');

        return $oldest ? Carbon::parse($oldest)->utc()->addHour()->addMinute()->startOfMinute() : null;
    }

    /** @param array{name?: string, schedule?: string, prompt?: string, enabled?: bool} $data */
    public function cronUpdate(Actor $actor, CronJob $job, array $data): CronJob
    {
        $this->ownCron($job);
        isset($data['schedule']) && $this->assertSchedule($data['schedule']);

        $job->update($data);
        $this->record($actor, 'cron.updated', "Scheduled job \"{$job->name}\" updated", "cron:{$job->id}");

        return $job;
    }

    /**
     * A person gives a scheduled job a spec, approved ahead of time: goal, scope and criteria, checked as a drafted spec is.
     * Every item the job fires then starts ready and runs the code-change pipeline, approved in that person's name. Null
     * takes it away. Only a person may, because it approves work nobody will see before it runs.
     *
     * @param  array{goal?: string|null, scope?: array<string, mixed>|null, criteria?: list<array<string, mixed>>}|null  $template
     */
    public function cronTemplateSet(Actor $actor, CronJob $job, ?array $template): CronJob
    {
        $this->ownCron($job);
        if (! $actor->isHuman()) {
            throw new OperationException('denied', 'Only a person approves a scheduled job\'s spec ahead of time.');
        }

        if ($template === null) {
            $job->update(['work_item_template' => null, 'template_approved_by_user_id' => null]);
            $this->record($actor, 'cron.template', "Scheduled job \"{$job->name}\" has no spec now", "cron:{$job->id}");

            return $job;
        }

        $goal = trim((string) ($template['goal'] ?? ''));
        if ($goal === '' || mb_strlen($goal) > 1000) {
            throw new OperationException('invalid', 'Give the goal in one or two sentences, at most 1000 characters.');
        }
        $job->update([
            'work_item_template' => ['goal' => $goal, 'scope' => $this->specScope($template['scope'] ?? null), 'criteria' => $this->specCriteria($template['criteria'] ?? [])],
            'template_approved_by_user_id' => $actor->user?->id,
        ]);
        $this->record($actor, 'cron.template', "Scheduled job \"{$job->name}\" runs the pipeline with a spec approved ahead of time", "cron:{$job->id}");

        return $job;
    }

    public function cronDelete(Actor $actor, CronJob $job): void
    {
        $this->ownCron($job);
        $job->delete();
        $this->record($actor, 'cron.deleted', "Scheduled job \"{$job->name}\" deleted", "cron:{$job->id}");
    }

    public function cronFind(int $id): CronJob
    {
        return $this->factory->cronJobs()->find($id) ?? throw new OperationException('not_found', 'No such scheduled job in this factory.');
    }

    private function ownCron(CronJob $job): void
    {
        if ($job->factory_id !== $this->factory->id) {
            throw new OperationException('not_found', 'No such scheduled job in this factory.');
        }
    }

    private function assertSchedule(string $expression): void
    {
        if (! app(CronRunner::class)->isValid($expression)) {
            throw new OperationException('invalid', 'Use a cron expression such as "*/15 * * * *".');
        }
    }

    /** One plain line: no heading marks, list marks, emphasis or backticks, because titles are shown as plain text. */
    public static function plainTitle(string $text): string
    {
        $line = trim((string) preg_replace('/^(#{1,6}\s+|[-*+>]\s+|\d+[.)]\s+)/', '', trim(strtok($text, "\n") ?: $text)));
        $line = (string) preg_replace(['/(\*\*|__)(.+?)\1/', '/(\*|_)(.+?)\1/', '/`([^`]*)`/'], ['$2', '$2', '$1'], $line);

        return mb_substr(trim($line), 0, 255) ?: 'Untitled';
    }

    private function own(Page $page): void
    {
        if ($page->factory_id !== $this->factory->id) {
            throw new OperationException('not_found', 'No such page in this factory.');
        }
    }

    /** True when $page sits somewhere inside $folder. */
    private function isInside(Page $page, Page $folder): bool
    {
        for ($parentId = $page->parent_id, $guard = 0; $parentId && $guard < 100; $guard++) {
            if ($parentId === $folder->id) {
                return true;
            }
            $parentId = Page::query()->whereKey($parentId)->value('parent_id');
        }

        return false;
    }

    private function descendants(Page $page): int
    {
        return count($this->descendantIds($page));
    }

    /** @return list<int> the ids of everything inside a folder, at any depth. Deleted pages are left out. */
    private function descendantIds(Page $page): array
    {
        $ids = [];
        $frontier = [$page->id];

        while ($frontier) {
            $frontier = Page::query()->whereIn('parent_id', $frontier)->pluck('id')->map(fn (mixed $id): int => (int) $id)->values()->all();
            $ids = [...$ids, ...$frontier];
        }

        return $ids;
    }
}
