export type FactorySummary = {
    uuid: string;
    name: string;
    mission: string | null;
    lifecycle: string;
    status: string;
    project: string;
    /** The template the factory started from, when it did. */
    template?: string | null;
    /** Empty until a person marks it live; retired when a person retired it. */
    stage?: 'empty' | 'running' | 'retired';
    /** Why it starts no work now, or null. */
    blocked?: string | null;
};

/** One agent on a factory's team, as the switcher shows it. */
/** The one list an agent keeps. The list pane shows only it while that agent is open. */
export type AgentListKind =
    | 'conversations'
    | 'work-items'
    | 'pages'
    | 'blueprints'
    | 'changes';

export type TeamMember = {
    handle: string;
    name: string;
    role: 'lead' | 'member';
    lane: string | null;
    list: AgentListKind | null;
    model: string | null;
    working: boolean;
    /** What the agent last said about where it stands, with team_status. Null when it never said. */
    status: {
        state: 'idle' | 'working' | 'waiting' | 'needs-person' | 'done';
        text: string | null;
        at: string | null;
    } | null;
    conversations: number;
    /** Pages this agent made. */
    pages: number;
    /** What the agent turns out, newest first: the lead's conversations, a member's pages. */
    recent: { label: string; conversation?: string; page?: number }[];
    /** Scheduled jobs that are on. Only the lead runs them, so null for a member. */
    crons: number | null;
    /** Dollars spent on this agent's answers today. Tokens with no known price are counted apart. */
    cost_today: number;
    tokens_today: number;
    unpriced_tokens_today: number;
    current: boolean;
};

/** A conversation the lead opened with a member. */
export type CostToday = {
    total: number;
    tokens: number;
    unpriced_tokens: number;
};

/** A team conversation: one thread several agents and people post into. */
export type RoomSummary = {
    /** The name it goes by, such as "C-1". */
    ref: string;
    title: string;
    status: 'open' | 'closed' | 'archived';
    at: string | null;
    /** More than two agents in it. */
    group: boolean;
    count: number;
    members: { handle: string; name: string; role: 'lead' | 'member' }[];
    /** A member is answering something from it now. */
    working: boolean;
    last: { author: string; text: string } | null;
};

export type TeamNote = {
    from: string;
    to: string;
    text: string;
    /** The tools it called before sending, such as "bash ×1, read_file ×2". */
    tools: string | null;
    /** The files it read, or "read no files". */
    read: string | null;
    /** It called no tools or read nothing, so what it says about the project is unchecked. */
    unchecked: boolean;
};

export type RoomMessage = {
    id: number;
    author: string;
    handle: string | null;
    role: 'lead' | 'member' | 'person';
    /** Handles of the members it asks to respond. Empty means nobody was named. */
    to: string[];
    text: string;
    /** The tools the sender called in that turn before it sent this, from the record. Null for a person. */
    work: string | null;
    at: string | null;
    /** Pictures a person attached, served through the factory's image route. */
    images: { url: string; name: string }[];
};

export type RoomView = RoomSummary & { messages: RoomMessage[] };

export type AgentSummary = {
    handle: string;
    role: 'lead' | 'member';
    lane: string | null;
    list: AgentListKind | null;
    /** The harnesses the agent has a tool of on, such as pages or team. The resources pane shows a section only for these. */
    harnesses: string[];
    name: string;
    runtime: string;
    provider: string | null;
    model: string | null;
    /** Whether the model can see pictures. null means the provider does not say. */
    vision: boolean | null;
    /** How many lines of each message this agent's chat shows before "Show all". Zero shows everything. */
    chat_lines: number;
};

export type ConversationSummary = {
    id: string;
    title: string;
    turn_status: 'idle' | 'thinking' | 'stopping' | 'failed';
    at: string | null;
};

export type ChatMessage = {
    id: string;
    role: 'user' | 'assistant';
    content: string;
    author: string;
    /** An automatic message (a subagent's result or news from a team conversation), which the chat renders as markdown. */
    subagent: boolean;
    /** A scheduled job's run in this agent's conversation for the job, such as Team catch-up. */
    job?: string | null;
    /** The team conversation this message brought news from, such as "C-1". */
    room: string | null;
    /** That news as one card per message: who to whom, the text, and what the sender really did, from the record. */
    notes: TeamNote[] | null;
    /** A person's answer to the agent's question, or decision on its request, sent to it as an automatic message. */
    reply: {
        kind: 'answered' | 'dismissed' | 'approved' | 'denied';
        title: string;
        asked: string;
        answer: string | null;
    } | null;
    at: string | null;
    images: { url: string; name: string }[];
    tools: ToolActivity[];
    citations: FileCitation[];
};

export type ToolActivity = {
    name: string;
    arguments: Record<string, unknown>;
    /** waiting: it asked for a person's approval. */
    status: 'completed' | 'failed' | 'waiting';
    gist: string;
    summary: string;
    /** How long it ran, from the executor's record of it. Null when there is none. */
    duration_ms: number | null;
};

/** A file reference the server checked against the project's workspace. */
export type FileCitation = {
    path: string;
    start: number | null;
    end: number | null;
};

export type Conversation = ConversationSummary & {
    pending_input: string | null;
    /** The message being answered now, presented like the stored ones. */
    pending: ChatMessage | null;
    turn_error: string | null;
    /** Messages up to this one were summarized, so the agent no longer sees them word for word. */
    compacted_through: string | null;
    summary: string | null;
    messages: ChatMessage[];
};

export type WorkItemSummary = {
    id: number;
    title: string;
    status: string;
    conversation_id: string | null;
    runs: number;
    created_at: string | null;
};

/** What agents changed in the factory's own copy outside a run, not yet committed. */
export type CopyChanges = {
    branch: string;
    files: { path: string; insertions: number; deletions: number }[];
    insertions: number;
    deletions: number;
};

/** The person's checkout or an agent's own worktree, with the link it is served at when a local server serves it. */
export type WorktreeRow = {
    kind: 'checkout' | 'agent';
    agent_id: number | null;
    name: string;
    handle: string | null;
    made: boolean;
    branch: string | null;
    path: string | null;
    url: string | null;
    files: number;
    /** What the branch changes against the checkout's branch, committed or not. */
    changed: { path: string; insertions: number; deletions: number }[];
    insertions: number;
    deletions: number;
    /** The open GitHub pull request from this branch, if there is one. */
    pull_request: { number: number; url: string } | null;
    /** Commits it made itself, and files it changed and has not committed. */
    own_commits: number;
    uncommitted: number;
    /** Commits it brought in from teammates' branches, to check or build on them. */
    brought: { from: string; commits: number }[];
};

/** An open GitHub pull request from one of the factory's agent branches, waiting for the person's review. */
export type PullRequestRow = {
    number: number;
    title: string;
    url: string;
    branch: string;
    base: string;
    handle: string;
    draft: boolean;
    /** GitHub's review decision: APPROVED, CHANGES_REQUESTED, REVIEW_REQUIRED, or null. */
    review: string | null;
    checks: 'passing' | 'failing' | 'pending' | null;
    files: { path: string; insertions: number; deletions: number; url: string }[];
    insertions: number;
    deletions: number;
    updated_at: string | null;
};

export type StepView = {
    key: string;
    type: string;
    status: string;
    seconds: number | null;
    runtime: string | null;
    model: string | null;
    output: string | null;
    error: string | null;
};

export type RunView = {
    id: number;
    status: string;
    agent: string | null;
    started_at: string | null;
    finished_at: string | null;
    steps: StepView[];
};

export type CriterionView = {
    id?: number;
    position?: number;
    text: string;
    kind: 'check' | 'review' | 'evidence';
    check_name: string | null;
    check_arg: string | null;
    files: string[] | null;
    status?: 'unknown' | 'pass' | 'fail';
    detail?: string | null;
};

export type SpecView = {
    status: 'none' | 'draft' | 'ready';
    goal: string | null;
    scope: { in: string[]; out: string[] } | null;
    approved_by: string | null;
    source: string;
    criteria: CriterionView[];
    checks: string[];
    drafted_by: 'agent' | 'person' | null;
    sent_back_at: string | null;
    feedback: SpecFeedbackView[];
};

export type SpecFeedbackView = {
    id: number;
    kind: 'edit' | 'send_back';
    note: string | null;
    by: string | null;
    at: string | null;
    removed: string[];
    added: string[];
    changed: string[];
    goal_changed: boolean;
    scope_changed: boolean;
};

export type ChangeSetView = {
    id: number;
    work_item_id: number;
    run_id: number;
    status: 'pending_review' | 'accepted' | 'rejected' | 'superseded';
    run_status: string;
    seconds: number | null;
    cost: number;
    base_commit: string;
    branch: string;
    commit: string | null;
    files_changed: number;
    insertions: number;
    deletions: number;
    too_large: boolean;
    files: { path: string; insertions: number; deletions: number }[];
    criteria: {
        position: number;
        text: string;
        kind: string;
        status: string;
        detail: string | null;
    }[];
    review_findings: string | null;
    plan: string | null;
    assumptions: {
        id: number;
        question: string;
        assumed: string;
        status: string;
        answer: string | null;
        differs: boolean;
    }[];
    decided_by: string | null;
    decided_at: string | null;
    decision_reason: string | null;
    reject_category: string | null;
    manual_estimate_minutes: number | null;
    review_opened_at: string | null;
    patch: string | null;
};

export type SelectedItem = {
    id: number;
    title: string;
    description: string | null;
    status: string;
    conversation_id: string | null;
    created_at: string | null;
    /** Who made it and the conversation it came out of. */
    origin: {
        by: string | null;
        room: { ref: string; title: string } | null;
        conversation_title: string | null;
    };
    spec: SpecView;
    changeSet: ChangeSetView | null;
    runs: RunView[];
};

export type PageNode = {
    id: number;
    parent_id: number | null;
    kind: 'page' | 'folder';
    title: string;
    updated_by: string;
    updated_at: string;
};

/** What an agent looked at before it wrote a page, from the record of its tool calls. */
export type PageEvidence = {
    files: string[];
    files_read: number;
    searches: number;
    listings: number;
    pages_read: number;
    summary: string;
};

export type PageView = {
    id: number;
    title: string;
    kind: 'page' | 'folder';
    html: string;
    updated_by: string;
    /** null when a person wrote the page, or it was written before this was recorded. */
    evidence: PageEvidence | null;
};

export type MemberPreset = { key: string; name: string; mission: string };

export type ContextInfo = {
    tokens: number;
    window: number;
    pct: number;
    compact_at_pct: number;
    force_at_pct: number;
    bar: 'inline' | 'full' | 'hidden';
    estimated: boolean;
    /** Whether older messages are summarized when the window fills. On a CLI the next turn then starts a fresh session. */
    compaction: boolean;
    /** Whether this conversation has been summarized at least once. */
    compacted: boolean;
};

/** One part of what an agent is told before the conversation. */
export type PromptSection = {
    key: 'custom' | 'team' | 'preferences' | 'summary';
    title: string;
    source: string;
    text: string;
    tokens: number;
};

export type PreferenceView = { id: number; text: string; by: string };

/** A collection a factory's blueprint gave it: its fields as data, and its newest records. */
export type CollectionField = {
    name: string;
    type: 'text' | 'markdown' | 'number' | 'boolean' | 'date';
    required?: boolean;
    about?: string;
};
export type CollectionRecordView = {
    id: number;
    created_by: string;
    updated_by: string | null;
    update_count: number;
    created_at: string | null;
    updated_at: string | null;
    [field: string]: unknown;
};
export type CollectionView = {
    key: string;
    name: string;
    about: string | null;
    fields: CollectionField[];
    records: number;
    items: CollectionRecordView[];
};

export type JobView = {
    id: number;
    item: number;
    title: string | null;
    agent: string | null;
    status: string;
    scheduled: boolean;
    started_at: string | null;
    finished_at: string | null;
    error: string | null;
};

export type AgentSettings = {
    name: string;
    handle: string;
    role: 'lead' | 'member';
    duty: 'none' | 'planner' | 'developer' | 'tester' | 'reviewer';
    lane: string | null;
    runtime: string;
    instructions: string | null;
    provider: string | null;
    model: string | null;
    reasoning: string | null;
    defaults: { provider: string | null; model: string | null };
    tools_supported: boolean;
    context: {
        window: number;
        compact_at_pct: number;
        force_at_pct: number;
        bar: 'inline' | 'full' | 'hidden';
        compaction: boolean;
        chat_lines: number;
    };
    /** The one list the agent keeps in the resources pane, and the lists it can keep. */
    list: AgentListKind | null;
    lists: AgentListKind[];
};

export type ToolSetting = {
    id: number;
    name: string;
    version: string;
    approved: boolean;
    description: string | null;
    enabled: boolean;
    group: string;
    params: { name: string; type: string; required: boolean }[];
};

export type SettingsPayload = {
    agent: AgentSettings | null;
    tools: ToolSetting[];
};

/** Where a local model's load has got to. percent is null when the provider does not report one. */
export type ModelLoadState = {
    status: 'loading' | 'loaded' | 'failed';
    percent: number | null;
    started_at: number;
    estimate: number | null;
    message: string | null;
    provider: string;
    model: string;
};

export type ApprovalView = {
    id: number;
    status: string;
    summary: string | null;
    action: Record<string, unknown> | null;
    work_item: string | null;
    created_at: string | null;
    /** A command step by step, in the factory's own words, with what each step can do. */
    explained:
        | {
              command: string;
              says: string;
              effect: 'reads' | 'changes' | 'runs' | 'network' | 'unknown';
          }[]
        | null;
};

export type DecisionView = {
    id: number;
    status: string;
    question: string;
    options: string[];
    answer: string | null;
    assumed: string | null;
    asked_by: string | null;
    created_at: string | null;
};

export type TraceTool = {
    tool: string;
    status: string;
    ms: number | null;
    subagent: boolean;
    error: string | null;
};

export type TraceTurn = {
    id: string;
    at: string;
    conversation: string;
    provider: string;
    model: string;
    input: number;
    output: number;
    tools: TraceTool[];
};

export type UsageRow = {
    provider: string;
    model: string;
    turns: number;
    input: number;
    cached: number;
    output: number;
};

export type ChangeView = {
    id: number;
    kind: string;
    subject: string;
    subject_name: string | null;
    before: Record<string, unknown> | null;
    after: Record<string, unknown> | null;
    reason: string | null;
    decided_by: string;
    at: string | null;
};

/** One version of a blueprint, the template a factory starts from. */
export type BlueprintVersionView = {
    version: number;
    status: 'draft' | 'active' | 'retired';
    name: string;
    created_by: string;
    at: string | null;
    body: Record<string, unknown>;
    cloned_from: string | null;
};

export type BlueprintChangeView = {
    id: number;
    version: number;
    kind: string;
    before: Record<string, unknown> | null;
    after: Record<string, unknown> | null;
    reason: string | null;
    decided_by: string;
    at: string | null;
};

export type BlueprintView = {
    key: string;
    name: string;
    description: string | null;
    active: number | null;
    versions: BlueprintVersionView[];
    changes: BlueprintChangeView[];
};

/** A factory the meta-factory reaches, with the blueprint version it is on and its owner agent. */
export type MetaFactoryRow = {
    id: number;
    uuid: string;
    name: string;
    project: string;
    status: string;
    mission: string;
    blueprint: { key: string; version: number } | null;
    newer_blueprint: number | null;
    stage: 'empty' | 'running' | 'retired';
    owner: string | null;
};

export type MetaView = {
    blueprints: BlueprintView[];
    factories: MetaFactoryRow[];
    /** The uuid of the factory that builds template changes. */
    builder: string | null;
    template_changes: TemplateChangeView[];
};

export type ActivityView = {
    id: number;
    actor: string;
    kind: string;
    subject: string | null;
    summary: string;
    at: string | null;
    undoable: boolean;
};

export type DoneWithoutYouView = {
    id: number;
    actor: string;
    kind: string;
    summary: string;
    at: string | null;
    /** Which record it was, such as "page 71". */
    what: string | null;
};

export type CronView = {
    id: number;
    name: string;
    schedule: string;
    prompt: string;
    enabled: boolean;
    last_run_at: string | null;
    next_run_at: string | null;
};

export type SubagentToolCallView = {
    tool: string;
    status: string;
    input: unknown;
    output: unknown;
    error: string | null;
    duration_ms: number;
};

export type SubagentView = {
    id: number;
    status: string;
    prompt: string;
    spawned_by: string;
    tools: string[];
    max_tool_calls: number;
    timeout_seconds: number;
    limit: string | null;
    partial: boolean;
    output: string | null;
    error: string | null;
    calls: number;
    created_at: string | null;
    started_at: string | null;
    finished_at: string | null;
    tool_calls?: SubagentToolCallView[];
};

export type SubagentDefaults = {
    max_tool_calls: number;
    timeout_seconds: number;
    max_concurrent: number;
};

/** A blueprint in the keeper's list. */
export type BlueprintListRow = {
    key: string;
    name: string;
    active: number | null;
    drafts: number[];
    factories: number;
    newest: number;
    /** How many harnesses its active version has on. */
    harnesses: number;
    /** in sync, building, draft waiting, N behind, or none active. */
    state: string;
};

/** A template-change job: a capability that takes code, from request to an active blueprint version. */
export type TemplateChangeView = {
    id: number;
    blueprint: string;
    title: string;
    goal: string;
    tools: string[];
    agents: string[] | null;
    status: string;
    step: 'draft' | 'build' | 'review' | 'ask' | 'land' | 'activate';
    /** Where it is on the human-near-the-loop strip. */
    stage: 'detected' | 'drafted' | 'built' | 'asked' | 'approved' | 'promoted';
    /** The next move is the person's. */
    waits_on_you: boolean;
    /** The question that gates landing it, when the keeper asked. */
    decision: DecisionView | null;
    blueprint_version: number | null;
    requested_by: string;
    builder: { name: string; uuid: string } | null;
    work_item: {
        id: number;
        title: string;
        status: string;
        spec_status: string;
        outcome: string | null;
    } | null;
    next: string | null;
    steps: { step: string; at: string; by: string; note: string | null }[];
    at: string | null;
    /** builder: built by the builder factory. direct: written by the keeper, one yes. */
    mode: 'builder' | 'direct';
    /** A direct change's code once submitted: its files with their diffs, and the checks it ran. */
    code: {
        commit: string | null;
        files_changed: number;
        insertions: number;
        deletions: number;
        files: {
            path: string;
            insertions: number;
            deletions: number;
            diff: string;
        }[];
        checks: { check: string; passed: boolean; exit_code: number | null }[];
        pull: string | null;
    } | null;
};

/** One of an agent's jobs, as its Jobs tab lists it. */
export type AgentJobView = {
    key: string;
    name: string;
    description: string;
    free: boolean;
    suggests: string | null;
    tool: string | null;
    last: { at: string | null; summary: string; by: string } | null;
};

/** A blueprint changelog entry as the Changelog tab tells it. */
export type BlueprintLogEntry = BlueprintChangeView & {
    heading: string;
    explains: string | null;
    harness: {
        id: number;
        title: string;
        goal: string;
        tools: string[];
        agents: string[] | null;
        commit: string | null;
        files_changed: number | null;
        insertions: number | null;
        deletions: number | null;
        files: {
            path: string;
            insertions: number;
            deletions: number;
            diff: string;
        }[];
        /** The work item in the builder, where the whole change is reviewed. */
        review: string | null;
    } | null;
};

/** What the open agent's list holds, when it keeps one the factory pages do not already carry. */
export type AgentListPayload =
    | { kind: 'blueprints'; blueprints: BlueprintListRow[] }
    | {
          kind: 'changes';
          /** Null when the owner's factory is gone or out of reach. */
          factory: { name: string; uuid: string } | null;
          changes: ChangeView[];
      }
    | { kind: Exclude<AgentListKind, 'blueprints' | 'changes'> };

export type BlueprintAgentView = {
    name: string;
    role: 'lead' | 'member';
    lane?: string | null;
    duty: string | null;
    list: AgentListKind | null;
    tools: string[];
    own_prompt: boolean;
};

/** One blueprint version in the focus pane: what it is for, what it makes, where it runs and how it changed. */
export type BlueprintDetail = {
    key: string;
    version: number;
    status: 'draft' | 'active' | 'retired';
    name: string;
    description: string | null;
    created_by: string;
    cloned_from: string | null;
    versions: { version: number; status: string }[];
    mission: string | null;
    runtime: string;
    model: string;
    agents: BlueprintAgentView[];
    owner: {
        lane: string | null;
        list: AgentListKind | null;
        tools: string[];
    } | null;
    counts: {
        agents: number;
        tools: number;
        prompts: number;
        factories: number;
        changes: number;
    };
    running: MetaFactoryRow[];
    /** Every tool group, with the tools the team starts with on. A group with none on is off until someone turns it on. */
    harnesses: {
        group: string;
        key: string | null;
        about: string | null;
        tools: number;
        on: string[];
        agents: string[];
    }[];
    changes: BlueprintLogEntry[];
    template_changes: TemplateChangeView[];
    body: Record<string, unknown>;
};

export type ChangeFocus = ChangeView & {
    factory: { name: string; uuid: string };
};

/** Where an agent last pointed the person's screen, within the minute. */
export type FocusRequest = {
    id: number;
    query: string | null;
    /** A page elsewhere on this server, such as another factory the meta-factory opened. */
    url: string | null;
    by: string;
};

/** A harness: a bundle of tools an agent gets together, with its key and what it lets the agent do. */
export type HarnessInfo = { key: string; about: string; core?: boolean };
