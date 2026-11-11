export type FactorySummary = {
    uuid: string;
    name: string;
    mission: string | null;
    lifecycle: string;
    status: string;
    project: string;
};

export type AgentSummary = {
    name: string;
    runtime: string;
    provider: string | null;
    model: string | null;
};

export type ConversationSummary = {
    id: string;
    title: string;
    turn_status: 'idle' | 'thinking' | 'failed';
};

export type ChatMessage = {
    id: string;
    role: 'user' | 'assistant';
    content: string;
    author: string;
    at: string | null;
};

export type Conversation = ConversationSummary & {
    pending_input: string | null;
    turn_error: string | null;
    messages: ChatMessage[];
};

export type WorkItemSummary = {
    id: number;
    title: string;
    status: string;
    conversation_id: string | null;
    runs: number;
};

export type StepView = {
    key: string;
    type: string;
    status: string;
    attempts: number;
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

export type SelectedItem = {
    id: number;
    title: string;
    description: string | null;
    status: string;
    conversation_id: string | null;
    runs: RunView[];
};
