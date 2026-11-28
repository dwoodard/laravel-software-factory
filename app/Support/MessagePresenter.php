<?php

namespace App\Support;

use App\Models\Agent;
use App\Models\ApprovalRequest;
use App\Models\Conversation;
use App\Models\CronJob;
use App\Models\Decision;
use App\Models\Room;
use App\Models\SubagentRun;
use App\Models\ToolCall;
use App\Operations\TeamRooms;
use App\Services\ImageUploads;
use App\Workspaces\Workspace;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Laravel\Ai\Models\ConversationMessage;

/**
 * Turns a stored conversation message into what the Agent pane shows: the reply text, the tools the agent used
 * (from the SDK's structured steps, never parsed out of text) and file citations that were checked against the
 * project's workspace. The agent's reasoning is stored with the message but is never sent to the browser.
 */
final class MessagePresenter
{
    /** Transport markers some local models leak into their text, such as <|channel|>. Hidden from display only. */
    private const LEAK = '/<\|[a-z_]+\|>/i';

    /** The same markers after a server took the <|...|> off, which leaves a call's header such as "to=functions.read_file?commentary". */
    private const BARE_LEAK = '/(?:^|\s)(?:(?:analysis|commentary|final)\s+)?to=(?:functions|container|browser)\.[A-Za-z_][\w.]*.*$/s';

    private const CITATION = '/(?<![\w\/.\-])((?:[\w.\-]+\/)*[\w.\-]*\w\.[A-Za-z0-9]{1,8})(?::(\d+)(?:[-–‑](\d+))?|\s*\((?:lines?\s*)?(\d+)\s*[-–‑]\s*(\d+)\))?/u';

    private ?Workspace $workspace;

    private string $imageDirectory;

    /** The same folder on the private disk, as the CLI runtimes store it. */
    private string $imageFolder;

    private string $factoryUuid;

    private string $agentName;

    public function __construct(private readonly Conversation $conversation)
    {
        $this->agentName = $conversation->agent ? $conversation->agent->name : 'Agent';
        $this->imageDirectory = ImageUploads::absoluteDirectory($conversation->factoryInstance);
        $this->imageFolder = ImageUploads::directory($conversation->factoryInstance);
        $this->factoryUuid = $conversation->factoryInstance->uuid;
        $workspace = Workspace::for($conversation->factoryInstance->project);
        $this->workspace = $workspace->exists() ? $workspace : null;
    }

    /** The text without anything from the first leaked transport marker on. */
    public static function stripLeak(string $text): string
    {
        $text = preg_match(self::LEAK, $text) ? trim((string) preg_replace('/<\|.*$/s', '', $text)) : $text;

        return preg_match(self::BARE_LEAK, $text) ? trim((string) preg_replace(self::BARE_LEAK, '', $text)) : $text;
    }

    /**
     * @param  array<int|string, string>  $authors  user names by id
     * @return array<string, mixed>|null null when the message should not be shown
     */
    public function present(ConversationMessage $message, array $authors): ?array
    {
        $content = (string) $message->content;

        if (preg_match(self::LEAK, $content)) {
            if ($message->role === 'user') {
                return null;
            }
            $content = self::stripLeak($content);
        }
        if ($message->role === 'assistant') {
            $content = self::stripLeak($content);
        }

        // The note that tells an agent to carry on after an unreadable tool call is for the agent. The person sees only what they wrote.
        if ($message->role === 'user') {
            $content = (string) preg_replace('/\n\n\[Automatic note: your first try at this message stopped.*\]\z/s', '', $content);
        }

        $subagent = $message->role === 'user' ? ($this->subagentResult($message, $content) ?? $this->jobRun($content) ?? $this->roomDelivery($content)) : null;
        // A CLI runtime stores its reply without the SDK's steps; its calls are in the executor's records for that turn.
        $tools = $message->role === 'assistant' ? ($this->tools((array) $message->steps, self::storedAt($message)) ?: $this->recorded($message)) : [];
        if ($message->role === 'assistant' && $content === '' && ! $tools) {
            return null;
        }

        return [
            'id' => $message->id,
            'role' => $message->role,
            'content' => $subagent['content'] ?? $content,
            // True only for a verified subagent result. The chat renders those as markdown, and a person's own text as plain text.
            'subagent' => $subagent !== null,
            'author' => $subagent['author'] ?? ($message->role === 'user' ? ($authors[$message->getAttribute('participant_id')] ?? 'Someone') : $this->agentName),
            // The team conversation this message brought news from, such as "C-1", so the chat can open it.
            'room' => $subagent['room'] ?? null,
            'notes' => $subagent['notes'] ?? null,
            // The scheduled job this message is a run of, shown collapsed under the job's name.
            'job' => $subagent['job'] ?? null,
            // A person's answer to a question or decision on a request, told to the agent as an automatic message.
            'reply' => $message->role === 'user' ? $this->reply($content) : null,
            'at' => $message->getAttribute('created_at')?->toIso8601String(),
            'images' => $this->images($message),
            'tools' => $tools,
            'citations' => $message->role === 'assistant' ? $this->citations($content) : [],
        ];
    }

    /**
     * A scheduled job's run, recorded in the agent's conversation for that job. It is shown as the job only when this
     * conversation really is that job's, so a person cannot make their own text look like one.
     *
     * @return array{author: string, content: string, job: string}|null
     */
    private function jobRun(string $content): ?array
    {
        if (! preg_match('/\A\[Automatic message: job (\d+) ran\.\]\n<job_prompt>\n(.*)\n<\/job_prompt>\z/s', $content, $m) || (int) $this->conversation->getAttribute('cron_job_id') !== (int) $m[1]) {
            return null;
        }
        $name = (string) (CronJob::query()->whereKey((int) $m[1])->value('name') ?? 'a scheduled job');

        return ['author' => "Job {$name}", 'content' => $m[2], 'job' => $name];
    }

    /**
     * The automatic message that hands a finished subagent's result to the conversation is stored as a user message.
     * It is shown as coming from the subagent, but only if that run really belongs to this conversation, so a person
     * cannot make their own text look like a subagent's by typing the same words.
     *
     * @return array{author: string, content: string, room?: string, notes?: list<array<string, mixed>>}|null
     */
    private function subagentResult(ConversationMessage $message, string $content): ?array
    {
        if (! preg_match('/\A\[Automatic message: subagent (\d+) (\w+)\..*?\]\n<subagent_result>\n(.*)\n<\/subagent_result>\z/s', $content, $m)) {
            return null;
        }

        $run = SubagentRun::query()->whereKey((int) $m[1])->where('conversation_id', $message->getAttribute('conversation_id'))->first();
        if (! $run) {
            return null;
        }

        return ['author' => "Subagent {$run->id}".($run->status === 'completed' ? '' : " ({$run->status})"), 'content' => $m[3]];
    }

    /**
     * What was said in a team conversation reaches an agent as one stored user message. It is shown as that
     * conversation's messages, each under its sender, but only when this conversation really is the agent's place in
     * that room, so a person typing the same words gets no such label.
     *
     * @return array{author: string, content: string, room: string, notes: list<array{from: string, to: string, text: string, tools: ?string, read: ?string, unchecked: bool}>}|null
     */
    private function roomDelivery(string $content): ?array
    {
        $header = '/\A'.str_replace('%s', '(.+?)', preg_quote(TeamRooms::HEADER, '/')).'((?:\n<message from="[^"\n]*" to="[^"\n]*">\n.*?\n<\/message>)+)\z/s';
        if (! preg_match($header, $content, $m) || ! preg_match('/\AC-(\d+)\z/', $m[1], $ref)) {
            return null;
        }

        $room = Room::query()->where('factory_id', $this->conversation->factory_id)->where('number', (int) $ref[1])
            ->whereHas('members', fn ($q) => $q->where('conversation_id', $this->conversation->id))->first();
        if (! $room) {
            return null;
        }

        preg_match_all('/\n<message from="([^"\n]*)" to="([^"\n]*)">\n(.*?)\n<\/message>/s', $m[6], $messages, PREG_SET_ORDER);
        $names = Agent::query()->where('factory_id', $this->conversation->factory_id)->pluck('name', 'handle');

        return [
            'author' => "{$room->ref()} {$room->title}", 'room' => $room->ref(),
            'content' => implode("\n\n", array_map(fn (array $x) => "**{$x[1]}** to {$x[2]}\n\n".preg_replace('/\n<work>(.*)<\/work>\z/s', "\n\n_$1_", $x[3]), $messages)),
            // The same messages, one card each: who to whom, the text, and what the sender really did, from the record.
            'notes' => array_map(fn (array $x) => self::note($x[1], $x[2], $x[3], $names->all()), $messages),
        ];
    }

    /**
     * @param  array<string, string>  $names  handle => name
     * @return array{from: string, to: string, text: string, tools: ?string, read: ?string, unchecked: bool}
     */
    private static function note(string $from, string $to, string $body, array $names): array
    {
        $work = preg_match('/\n<work>(.*)<\/work>\z/s', $body, $w) ? $w[1] : null;
        $text = trim((string) preg_replace('/\n<work>.*<\/work>\z/s', '', $body));
        $person = str_ends_with($from, ', a person');
        $name = $person ? substr($from, 0, -10) : ($names[$from] ?? ucfirst($from));
        // Agents often start with their own name ("Tester: ..."), which the card already shows.
        $text = (string) preg_replace('/\A(?:'.preg_quote($name, '/').'|'.preg_quote($from, '/').')\s*:\s*/i', '', $text);
        $recipients = $to === 'nobody by name' ? 'everyone' : implode(', ', array_map(fn (string $h) => $names[trim($h)] ?? trim($h), explode(',', $to)));

        $tools = $read = null;
        if ($work !== null && preg_match('/\ATool calls before this message, from the record: (.+?)\.(?: (.*))?\z/s', $work, $t)) {
            $tools = preg_replace('/(\w+) (\d+)/', '$1 ×$2', $t[1]);
            $read = isset($t[2]) && $t[2] !== '' ? rtrim((string) preg_replace(['/\AIt read no files or pages\.?/', '/\AFiles read: /'], ['read no files', 'read '], $t[2]), '.') : null;
        }

        return ['from' => $name, 'to' => $recipients, 'text' => $text, 'tools' => $tools, 'read' => $read,
            'unchecked' => ! $person && ($work === null || str_starts_with($work, 'No tool calls') || $read === 'read no files')];
    }

    /**
     * The automatic message that tells an agent how a person answered its question or decided its request. It is shown as
     * that answer, read from the question or request itself, and only when that one was asked from this conversation, so
     * a person typing the same words gets no such card.
     *
     * @return array{kind: string, title: string, asked: string, answer: string|null}|null
     */
    private function reply(string $content): ?array
    {
        if (preg_match('/\A\[Automatic message: I (answered|dismissed) your question (\d+) /', $content, $m)) {
            $decision = Decision::query()->whereKey((int) $m[2])->where('conversation_id', $this->conversation->id)->where('status', $m[1])->first();

            return $decision ? ['kind' => $m[1], 'title' => ($m[1] === 'answered' ? 'Answered' : 'Dismissed')." question {$decision->id}", 'asked' => (string) $decision->question, 'answer' => $decision->answer] : null;
        }

        if (preg_match('/\A\[Automatic message: I (approved|denied) request (\d+): /', $content, $m)) {
            $approval = ApprovalRequest::query()->whereKey((int) $m[2])->where('factory_id', $this->conversation->factory_id)
                ->whereIn('status', $m[1] === 'approved' ? ['approved', 'consumed'] : ['denied'])->first();
            if (! $approval || data_get($approval->requested_action, 'conversation') !== $this->conversation->id) {
                return null;
            }

            return ['kind' => $m[1], 'title' => ucfirst($m[1])." request {$approval->id}", 'asked' => (string) $approval->summary, 'answer' => null];
        }

        return null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $steps
     * @return list<array{name: string, arguments: array<string, mixed>, status: string, summary: string, duration_ms: int|null}>
     */
    private function tools(array $steps, ?CarbonInterface $at = null): array
    {
        $tools = [];
        foreach ($steps as $step) {
            foreach ((array) ($step['tool_calls'] ?? []) as $call) {
                $result = (string) ($call['result'] ?? '');
                $decoded = json_decode($result, true);
                $failed = is_array($decoded) && array_key_exists('error', $decoded);

                $name = (string) ($call['name'] ?? 'tool');
                $tools[] = [
                    'name' => $name,
                    'arguments' => (array) ($call['arguments'] ?? []),
                    'status' => $failed ? 'failed' : 'completed',
                    'gist' => $this->gist($name, is_array($decoded) ? $decoded : null, $result),
                    'summary' => Str::limit($failed ? (string) $decoded['error'] : $result, 300),
                    'duration_ms' => $this->duration($name, (array) ($call['arguments'] ?? []), $at),
                ];
            }
        }

        return array_slice($tools, 0, 60);
    }

    /** When a message was stored. The SDK's model does not declare the column, so it is read and parsed here. */
    private static function storedAt(ConversationMessage $message): ?CarbonInterface
    {
        $at = $message->getAttribute('created_at');

        return $at ? Carbon::parse($at) : null;
    }

    /** @var list<int>|null when each assistant reply in this conversation was stored, oldest first, loaded once */
    private ?array $replies = null;

    /**
     * The calls an agent made for one reply, from the executor's records: those made after the reply before it and by the
     * time this one was stored. For a CLI runtime this is the only record of what it did, and it carries each duration.
     *
     * @return list<array{name: string, arguments: array<string, mixed>, status: string, gist: string, summary: string, duration_ms: int|null}>
     */
    private function recorded(ConversationMessage $message): array
    {
        $at = self::storedAt($message)?->getTimestamp();
        if ($at === null) {
            return [];
        }
        $this->replies ??= array_values(ConversationMessage::query()->where('conversation_id', $this->conversation->id)->where('role', 'assistant')
            ->orderBy('created_at')->pluck('created_at')->map(fn ($t): int => (int) Carbon::parse($t)->getTimestamp())->all());
        $before = array_values(array_filter($this->replies, fn (int $t): bool => $t < $at));
        $from = $before === [] ? 0 : end($before);

        return array_values(ToolCall::query()->where('conversation_id', $this->conversation->id)->where('agent_id', $this->conversation->agent_id)
            ->where('created_at', '>', Carbon::createFromTimestamp($from))->where('created_at', '<=', Carbon::createFromTimestamp($at))
            ->where('status', '!=', 'running')->orderBy('id')->limit(60)->get()
            ->map(function (ToolCall $c): array {
                $failed = $c->status !== 'completed';
                $output = $failed ? ['error' => (string) ($c->error ?? $c->status)] : (array) ($c->output ?? []);
                // A call that asked for a person's approval did not fail: it waits on them.
                $status = match ($c->status) {
                    'completed' => 'completed',
                    'approval_required' => 'waiting',
                    default => 'failed',
                };

                return ['name' => $c->tool, 'arguments' => (array) ($c->input ?? []), 'status' => $status,
                    'gist' => $this->gist($c->tool, $output, ''), 'summary' => Str::limit($failed ? (string) $output['error'] : (string) json_encode($output), 300), 'duration_ms' => (int) $c->duration_ms];
            })->all());
    }

    /** @var list<array{id: int, tool: string, input: string, duration_ms: int, at: int}>|null this conversation's recorded calls, loaded once */
    private ?array $calls = null;

    /** @var array<int, true> recorded calls already matched to a step, so two identical calls each get their own */
    private array $matched = [];

    /**
     * How long a call took, from the executor's record of it. A message's steps do not carry the record's id, so the
     * record is matched by tool and arguments: the latest unmatched one made by this point in the conversation. Null when
     * there is none, such as a CLI's own file tools, which the executor never sees.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function duration(string $tool, array $arguments, ?CarbonInterface $at): ?int
    {
        $this->calls ??= array_values(ToolCall::query()->where('conversation_id', $this->conversation->id)->orderByDesc('id')->limit(2000)
            ->get(['id', 'tool', 'input', 'duration_ms', 'created_at'])
            ->map(fn (ToolCall $c): array => ['id' => $c->id, 'tool' => $c->tool, 'input' => self::canonical($c->input ?? []), 'duration_ms' => (int) $c->duration_ms, 'at' => $c->created_at->getTimestamp()])->all());
        $input = self::canonical($arguments);
        $limit = $at ? $at->getTimestamp() + 5 : PHP_INT_MAX;
        foreach ([true, false] as $exact) {
            foreach ($this->calls as $c) {
                if (! isset($this->matched[$c['id']]) && $c['tool'] === $tool && $c['at'] <= $limit && (! $exact || $c['input'] === $input)) {
                    $this->matched[$c['id']] = true;

                    return $c['duration_ms'];
                }
            }
        }

        return null;
    }

    /** Arguments as JSON with every object's keys sorted, so the same call compares equal however it was stored. */
    private static function canonical(mixed $value): string
    {
        $sort = function (mixed $v) use (&$sort): mixed {
            if (! is_array($v)) {
                return $v;
            }
            $v = array_map($sort, $v);
            array_is_list($v) || ksort($v);

            return $v;
        };

        return (string) json_encode($sort($value));
    }

    /**
     * The pictures attached to a message, as links that go through the authorized route. An attachment is shown only if
     * it is one of this factory's own stored files, so a stored path can never point somewhere else.
     *
     * @return list<array{url: string, name: string}>
     */
    private function images(ConversationMessage $message): array
    {
        $images = [];
        foreach ((array) $message->attachments as $attachment) {
            $path = (string) ($attachment['path'] ?? '');
            $name = basename($path);

            // The factory agent stores the full path and the CLI runtimes the path on the disk. Either must be this factory's folder.
            if (($attachment['type'] ?? '') === 'local-image' && in_array(dirname($path), [$this->imageDirectory, $this->imageFolder], true) && preg_match(ImageUploads::NAME, $name) === 1) {
                $images[] = ['url' => route('factory.images.show', ['factory' => $this->factoryUuid, 'image' => $name]), 'name' => $name];
            }
        }

        return $images;
    }

    /**
     * What a call returned, in one short line. It is worked out from the whole result here, because the copy sent to the
     * browser is cut short and may no longer be readable data.
     *
     * @param  array<string, mixed>|null  $r
     */
    private function gist(string $tool, ?array $r, string $raw): string
    {
        if ($r === null) {
            return Str::limit(trim($raw), 100);
        }
        if (array_key_exists('error', $r)) {
            return Str::limit((string) $r['error'], 140);
        }
        if (! empty($r['approval_required'])) {
            return 'waiting for a person to approve: '.Str::limit((string) ($r['summary'] ?? ''), 120);
        }

        $n = fn (string $key) => count((array) ($r[$key] ?? []));
        $s = fn (string $key) => (string) ($r[$key] ?? '');
        $plural = fn (int $count, string $word) => $count.' '.($count === 1 ? $word : Str::plural($word));

        // A collection's tools are named after it (notes_save, notes_list), so they are told apart by their action.
        if (preg_match('/^([a-z][a-z0-9_]*)_(save|list|read|delete)$/', $tool, $m) && (isset($r['record']) || isset($r['records']) || isset($r['deleted']))) {
            return match ($m[2]) {
                'save' => ($s('saved') === 'new' ? 'saved ' : 'changed ').$m[1].' record '.data_get($r, 'record.id'),
                'list' => $plural($n('records'), 'record').' in '.$m[1],
                'read' => $m[1].' record '.data_get($r, 'record.id'),
                default => 'deleted '.$m[1].' record '.$s('deleted'),
            };
        }

        $gist = match ($tool) {
            'list_models' => $plural(collect((array) ($r['providers'] ?? []))->sum(fn ($p) => count((array) ($p['models'] ?? []))), 'model').' listed, now '.data_get($r, 'current.provider').'/'.data_get($r, 'current.model'),
            'get_settings' => implode(' · ', array_filter([$s('provider').'/'.$s('model'), $s('reasoning') ? 'reasoning '.$s('reasoning') : '', isset($r['context_window']) ? $r['context_window'].' token window' : '', $s('theme') ? $s('theme').' theme' : ''])),
            'update_settings' => 'changed '.implode(', ', (array) ($r['updated'] ?? [])),
            'list_pages' => $plural($n('pages'), 'page'),
            'read_page' => isset($r['pages']) ? $plural($n('pages'), 'page').($n('not_found') ? ', '.$n('not_found').' not found' : '') : $s('title'),
            'write_page' => isset($r['pages']) ? $plural($n('pages'), 'page').' written' : '"'.$s('title').'"',
            'delete_page' => 'deleted '.$s('deleted').' of '.$s('requested'),
            'move_page' => isset($r['moved']) ? 'moved '.$s('moved') : 'now in '.($r['parent_id'] ?? null ? 'folder '.$s('parent_id') : 'the top level'),
            'create_folder' => isset($r['folders']) ? $plural($n('folders'), 'folder').' created' : '"'.$s('title').'"',
            'list_work_items' => $plural($n('work_items'), 'item'),
            'create_work_item' => isset($r['work_items']) ? $plural($n('work_items'), 'item').' created' : '#'.data_get($r, 'work_item.id').' '.data_get($r, 'work_item.title'),
            'list_cron_jobs' => $plural($n('cron_jobs'), 'job'),
            'list_worktrees' => $plural($n('worktrees'), 'worktree'),
            'capture_factory' => 'drafted '.$s('blueprint'),
            'commit_work' => 'committed '.$s('commit').' on '.$s('branch'),
            'merge_to_main' => 'merged '.$s('merged').' into '.$s('into').', '.$s('from').' to '.$s('to'),
            'cli_read', 'cli_grep', 'cli_glob' => '',
            'merge_teammate_branch' => 'brought in '.$s('branch').', '.$plural($n('commits'), 'commit').($n('not_brought') ? ', '.$n('not_brought').' uncommitted not brought' : ''),
            'create_cron_job' => isset($r['jobs']) ? $plural($n('jobs'), 'job').' scheduled' : $s('schedule'),
            'delete_cron_job' => 'deleted '.$s('deleted'),
            'list_team' => $plural($n('team'), 'agent').' on the team',
            'add_team_member' => 'added '.$s('handle'),
            'team_status' => $s('state').($s('text') !== '' ? ': '.$s('text') : ''),
            'update_team_conversation' => $s('conversation').' is '.$s('status').($s('title') !== '' ? ', "'.$s('title').'"' : ''),
            'team_send' => 'sent in '.$s('conversation').' to '.implode(', ', (array) ($r['to'] ?? [])),
            'team_read' => isset($r['conversations']) ? $plural($n('conversations'), 'conversation') : $s('conversation').', '.$plural($n('messages'), 'message'),
            'update_team_member' => 'changed '.$s('member').': '.(implode(', ', [...(array) ($r['updated'] ?? []), ...array_map(fn ($t) => '+'.$t, (array) ($r['tools_on'] ?? [])), ...array_map(fn ($t) => '-'.$t, (array) ($r['tools_off'] ?? []))]) ?: 'nothing'),
            'remove_team_member' => 'removed '.$s('removed'),
            'draft_spec' => 'spec drafted for #'.data_get($r, 'work_item.id').' with '.$plural(count((array) data_get($r, 'work_item.criteria', [])), 'criterion'),
            'get_work_item' => '#'.data_get($r, 'work_item.id').' '.data_get($r, 'work_item.title').' (spec '.data_get($r, 'work_item.spec_status').')',
            'judge_criterion' => 'criterion '.data_get($r, 'criterion.id').' '.data_get($r, 'criterion.status'),
            'show_diff' => $plural($n('files'), 'file').' changed, +'.$s('insertions').' -'.$s('deletions'),
            'list_checks' => $plural($n('checks'), 'check'),
            'run_check' => $s('check').' exit '.($r['exit_code'] ?? 'none').(! empty($r['timed_out']) ? ' (timed out)' : ''),
            'interrupt_member' => $n('stopped') ? 'stopped '.$s('member') : $s('member').' was not answering',
            'ask_person' => 'asked the person (question '.$s('decision_id').')'.($s('assumed') !== '' ? ', going ahead with "'.$s('assumed').'"' : ''),
            'set_theme' => $s('theme'),
            'factory_registry' => $plural($n('blueprints'), 'blueprint').', '.$plural($n('factories'), 'factory').', '.((int) data_get($r, 'waiting_on_person.approvals') + (int) data_get($r, 'waiting_on_person.decisions') + (int) data_get($r, 'waiting_on_person.drafts')).' waiting on you',
            'request_capability' => 'template change '.data_get($r, 'template_change.id').' requested: '.data_get($r, 'template_change.title'),
            'list_template_changes' => $plural($n('template_changes'), 'template change'),
            'build_capability' => 'opened template change '.data_get($r, 'template_change.id').': '.data_get($r, 'template_change.title'),
            'submit_capability' => 'checks passed, asked the person about template change '.data_get($r, 'template_change.id'),
            'land_capability' => 'landed as '.data_get($r, 'template_change.blueprint').' v'.data_get($r, 'template_change.blueprint_version'),
            'run_job' => $s('summary'),
            'team_withdraw' => 'withdrew '.$s('withdrawn'),
            'agent_identity' => $s('name').' ('.$s('handle').')',
            'factory_open' => 'opened '.$s('factory'),
            'decline_template_change' => 'declined template change '.data_get($r, 'template_change.id'),
            'retire_factory' => 'retired '.$s('retired'),
            'focus_ui' => 'showed you '.$s('focus'),
            'list_blueprints' => $plural($n('blueprints'), 'blueprint'),
            'read_blueprint' => data_get($r, 'blueprint.key').' v'.data_get($r, 'blueprint.version').' ('.data_get($r, 'blueprint.status').')',
            'clone_blueprint', 'change_blueprint', 'propose_backport' => $s('blueprint').' drafted, waiting for a person',
            'spin_up_factory' => 'started '.data_get($r, 'factory.name').' from '.data_get($r, 'factory.blueprint.key'),
            'list_factories' => $plural($n('factories'), 'factory'),
            'read_factory' => data_get($r, 'factory.name').': '.$plural(count((array) ($r['team'] ?? [])), 'agent').', '.$plural(count((array) ($r['changes'] ?? [])), 'change'),
            'hire_factory_owner' => 'hired '.$s('owner'),
            'change_factory' => 'changed '.$s('factory').': '.implode(', ', (array) ($r['changed'] ?? [])),
            'mailbox_send' => 'sent mailbox message '.$s('mailbox_id'),
            'mailbox_list' => $plural($n('messages'), 'message'),
            'mailbox_read' => 'message '.$s('id').' '.$s('status'),
            'list_files' => isset($r['results']) ? $plural($n('results'), 'folder').' listed' : $plural($n('entries'), 'entry'),
            'read_file' => isset($r['files']) ? $plural($n('files'), 'file').' read' : 'lines '.$s('start_line').'-'.$s('end_line').' of '.$s('total_lines'),
            'search_files' => isset($r['results']) ? $plural(collect((array) $r['results'])->sum(fn ($x) => count((array) ($x['matches'] ?? []))), 'match') : $plural($n('matches'), 'match'),
            default => collect($r)->filter(fn ($v) => is_scalar($v))->take(3)->map(fn ($v, $k) => $k.' '.$v)->implode(' · '),
        };

        return Str::limit(trim((string) $gist), 140);
    }

    /**
     * File references in the text that exist in the workspace. Anything else is left as plain text.
     *
     * @return list<array{path: string, start: int|null, end: int|null}>
     */
    private function citations(string $content): array
    {
        if (! $this->workspace || ! preg_match_all(self::CITATION, $content, $matches, PREG_SET_ORDER)) {
            return [];
        }

        $found = [];
        foreach ($matches as $m) {
            $path = $m[1];
            $start = ($m[2] ?? '') !== '' ? (int) $m[2] : (($m[4] ?? '') !== '' ? (int) $m[4] : null);
            $end = ($m[3] ?? '') !== '' ? (int) $m[3] : (($m[5] ?? '') !== '' ? (int) $m[5] : null);
            $key = $path.':'.$start.'-'.$end;

            if (! isset($found[$key]) && $this->workspace->has($path)) {
                $found[$key] = ['path' => $path, 'start' => $start, 'end' => $end];
            }
        }

        return array_slice(array_values($found), 0, 12);
    }
}
