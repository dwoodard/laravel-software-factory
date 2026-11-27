<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Paperclip, Square, Trash2, X } from '@lucide/vue';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import ContextBar from '@/components/factory/ContextBar.vue';
import NavBar from '@/components/factory/NavBar.vue';
import ApprovalCard from '@/components/factory/ApprovalCard.vue';
import DecisionCard from '@/components/factory/DecisionCard.vue';
import DoneWithoutYouCard from '@/components/factory/DoneWithoutYouCard.vue';
import TeamNotes from '@/components/factory/TeamNotes.vue';
import ConversationPicker from '@/components/factory/ConversationPicker.vue';
import ClampedBlock from '@/components/factory/ClampedBlock.vue';
import MarkdownContent from '@/components/factory/MarkdownContent.vue';
import ModelLoadBar from '@/components/factory/ModelLoadBar.vue';
import ModelPicker, {
    type ModelOption,
} from '@/components/factory/ModelPicker.vue';
import ToolActivity from '@/components/factory/ToolActivity.vue';
import { confirmAction } from '@/composables/useConfirm';
import { useModelLoad } from '@/composables/useModelLoad';
import { plainTitle } from '@/lib/markdown';
import { stamp } from '@/lib/time';
import { textToolCall } from '@/lib/textToolCall';
import type {
    AgentSummary,
    ChatMessage,
    FileCitation,
    ContextInfo,
    Conversation,
    ConversationSummary,
    ApprovalView,
    DoneWithoutYouView,
    DecisionView,
} from '@/types/factory';

const props = defineProps<{
    base: string;
    agent: AgentSummary | null;
    conversations: ConversationSummary[];
    conversation: Conversation | null;
    errors: Record<string, string>;
    context: ContextInfo | null;
    canManage?: boolean;
    /** Questions agents have put to the person and that wait for an answer. */
    decisions?: DecisionView[];
    approvals?: ApprovalView[];
    doneWithoutYou?: DoneWithoutYouView[];
}>();

// While the agent is working, show a local model's load if that is what it is waiting for.
const { load: modelLoad, offset: clockOffset } = useModelLoad(
    () => props.base,
    () => props.conversation?.turn_status === 'thinking',
);

// How many lines of a message show before "Show all": a setting of this agent, in Settings, Agent.
const chatLines = computed(() => props.agent?.chat_lines ?? 0);
// The message being answered now is shown in the list like the others, until the answer stores it.
const shownMessages = computed(() => [
    ...(props.conversation?.messages ?? []),
    ...(props.conversation?.turn_status === 'thinking' &&
    props.conversation.pending
        ? [props.conversation.pending]
        : []),
]);

const text = ref('');
const draft = ref<{ title: string; description: string } | null>(null);
const list = ref<HTMLElement>();

const open = (id: string) =>
    router.get(props.base, { conversation: id }, { preserveScroll: true });
// A team conversation opens in the focus pane, beside this chat.
const openRoom = (ref: string) =>
    router.get(
        props.base,
        {
            open: ref,
            ...(props.conversation
                ? { conversation: props.conversation.id }
                : {}),
        },
        { preserveScroll: true },
    );
const start = () => router.post(`${props.base}/conversations`);
// An agent with no conversation yet is opened one, so the person can type at once and does not have to press New. Starting
// again while the last conversation is still empty gives that one back, so this never piles up empty conversations.
const opening = ref(false);
watch(
    () =>
        [
            props.agent?.handle,
            props.conversation?.id,
            props.conversations.length,
        ] as const,
    ([handle, current, count]) => {
        if (!handle || current || count || !props.canManage || opening.value)
            return;
        opening.value = true;
        router.post(
            `${props.base}/conversations`,
            {},
            { preserveScroll: true, onFinish: () => (opening.value = false) },
        );
    },
    { immediate: true },
);

const removeConversation = async () => {
    const c = props.conversation;
    if (!c) return;
    const ok = await confirmAction({
        title: `Delete "${plainTitle(c.title)}"?`,
        description:
            'This permanently deletes the conversation and its messages. It cannot be undone.',
        confirmLabel: 'Delete conversation',
        destructive: true,
    });
    if (ok)
        router.delete(`${props.base}/conversations/${c.id}`, {
            onSuccess: () => toast.success('Conversation deleted.'),
            onError: (e) =>
                toast.error(
                    String(
                        Object.values(e)[0] ??
                            'Could not delete the conversation.',
                    ),
                ),
        });
};

// --- pictures: paste, drop or pick up to four, then send them with the message ----------------------------------------
const MAX_IMAGES = 4;
const MAX_BYTES = 5 * 1024 * 1024;
const TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];
type Attached = { file: File; url: string };
const attached = ref<Attached[]>([]);
const picker = ref<HTMLInputElement>();
const dragOver = ref(false);
const viewing = ref<{ url: string; name: string } | null>(null);

const addFiles = (files: File[]) => {
    for (const file of files) {
        if (!TYPES.includes(file.type)) {
            toast.error(
                `${file.name || 'That file'} is not a PNG, JPEG, GIF or WebP picture.`,
            );
            continue;
        }
        if (file.size > MAX_BYTES) {
            toast.error(`${file.name || 'That picture'} is larger than 5 MB.`);
            continue;
        }
        if (attached.value.length >= MAX_IMAGES) {
            toast.error(`At most ${MAX_IMAGES} pictures in one message.`);
            break;
        }
        attached.value.push({ file, url: URL.createObjectURL(file) });
    }
};
const removeAttached = (index: number) => {
    URL.revokeObjectURL(attached.value[index].url);
    attached.value.splice(index, 1);
};
const clearAttached = () => {
    attached.value.forEach((a) => URL.revokeObjectURL(a.url));
    attached.value = [];
};
onBeforeUnmount(clearAttached);

const onPaste = (event: ClipboardEvent) => {
    const pictures = [...(event.clipboardData?.files ?? [])].filter((f) =>
        f.type.startsWith('image/'),
    );
    if (!pictures.length) return; // plain text pastes as usual
    event.preventDefault();
    addFiles(pictures);
};
const onDrop = (event: DragEvent) => {
    dragOver.value = false;
    addFiles([...(event.dataTransfer?.files ?? [])]);
};
const onPick = (event: Event) => {
    const input = event.target as HTMLInputElement;
    addFiles([...(input.files ?? [])]);
    input.value = '';
};

// A picture sent to a model that cannot see it would be ignored, so say so before sending.
const blind = computed(
    () => attached.value.length > 0 && props.agent?.vision === false,
);
const canSend = computed(
    () =>
        (text.value.trim() !== '' || attached.value.length > 0) &&
        !blind.value &&
        !['thinking', 'stopping'].includes(
            props.conversation?.turn_status ?? '',
        ),
);

// When the model cannot see pictures, offer the ones that can. The list comes from the same provider catalog as Settings.
type Choice = {
    provider: string;
    id: string;
    tools: boolean | null;
    context: number | null;
    loaded: boolean | null;
};
const visionChoices = ref<Choice[] | null>(null);
const loadChoices = async () => {
    if (visionChoices.value !== null) return;
    visionChoices.value = [];
    try {
        const response = await fetch(`${props.base}/models`, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        if (!response.ok) return;
        const providers = (await response.json()).providers as {
            name: string;
            configured: boolean;
            models: (Omit<Choice, 'provider'> & { vision: boolean | null })[];
        }[];
        visionChoices.value = providers
            .filter((p) => p.configured)
            .flatMap((p) =>
                p.models
                    .filter((m) => m.vision === true)
                    .map((m) => ({
                        provider: p.name,
                        id: m.id,
                        tools: m.tools,
                        context: m.context,
                        loaded: m.loaded,
                    })),
            )
            // Models already loaded first, then ones that also call tools.
            .sort(
                (a, b) =>
                    Number(!!b.loaded) - Number(!!a.loaded) ||
                    Number(!!b.tools) - Number(!!a.tools),
            );
    } catch {
        visionChoices.value = [];
    }
};
watch(blind, (isBlind) => isBlind && loadChoices(), { immediate: true });

// What is answering: the provider and model, or the CLI's name (its own default model when none is set).
const RUNTIME_NAMES: Record<string, string> = {
    'codex-cli': 'Codex CLI',
    'claude-cli': 'Claude CLI',
};
const modelLabel = computed(() => {
    const a = props.agent;
    if (!a) return '';
    const cli = RUNTIME_NAMES[a.runtime];
    if (cli) return a.model ? `${cli} · ${a.model}` : `${cli} · default model`;
    return [a.provider, a.model].filter(Boolean).join(' · ') || 'No model set';
});

// The model dropdown by the message box. It lists every runtime that can answer: the factory agent's providers, and each
// CLI that is signed in. Picking a model from another runtime switches the agent to that runtime as well.
const options = ref<ModelOption[]>([]);
const isCli = computed(
    () => !!props.agent && props.agent.runtime in RUNTIME_NAMES,
);
// An answer is in progress while the agent thinks, and until a stopped answer has ended.
const thinking = computed(() =>
    ['thinking', 'stopping'].includes(props.conversation?.turn_status ?? ''),
);
const stop = () =>
    props.conversation &&
    router.post(
        `${props.base}/conversations/${props.conversation.id}/stop`,
        {},
        { preserveScroll: true, preserveState: true },
    );
// An option's value names the runtime, the provider (empty for a CLI) and the model: "runtime::provider::model".
const optionValue = (runtime: string, provider: string, model: string) =>
    `${runtime}::${provider}::${model}`;
const currentModel = computed(() => {
    const a = props.agent;
    if (!a) return '';
    return isCli.value
        ? optionValue(a.runtime, '', a.model ?? '')
        : optionValue('laravel-ai', a.provider ?? '', a.model ?? '');
});
// The saved model stays in the list even when its runtime no longer offers it, so the picker never hides what is in use.
const shownOptions = computed(() =>
    options.value.some((o) => o.value === currentModel.value)
        ? options.value
        : [
              { value: currentModel.value, label: modelLabel.value },
              ...options.value,
          ],
);

async function loadOptions() {
    if (!props.agent || !props.canManage) return;
    const json = async (url: string) => {
        try {
            const res = await fetch(url, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            return res.ok ? await res.json() : null;
        } catch {
            return null;
        }
    };
    const [catalog, ...clis] = await Promise.all([
        json(`${props.base}/models`),
        ...Object.keys(RUNTIME_NAMES).map((runtime) =>
            json(`${props.base}/runtime-status?runtime=${runtime}`),
        ),
    ]);

    const list: ModelOption[] = [];
    for (const p of (
        (catalog?.providers ?? []) as {
            name: string;
            configured: boolean;
            models: { id: string }[];
        }[]
    ).filter((p) => p.configured)) {
        for (const m of p.models)
            list.push({
                value: optionValue('laravel-ai', p.name, m.id),
                label: m.id,
                group: p.name,
            });
    }
    for (const cli of clis as ({
        runtime: string;
        signed_in: boolean;
        models: { id: string; label: string }[];
    } | null)[]) {
        // A CLI nobody signed in to cannot answer, so it is offered only when it is the one in use.
        if (!cli || (!cli.signed_in && cli.runtime !== props.agent?.runtime))
            continue;
        const group =
            RUNTIME_NAMES[cli.runtime] +
            (cli.signed_in ? '' : ' (not signed in)');
        list.push({
            value: optionValue(cli.runtime, '', ''),
            label: 'Default model',
            group,
        });
        for (const m of cli.models)
            list.push({
                value: optionValue(cli.runtime, '', m.id),
                label: m.label,
                group,
            });
    }
    options.value = list;
}
watch(
    () => [props.agent?.handle, props.canManage],
    () => {
        options.value = [];
        void loadOptions();
    },
    { immediate: true },
);

function pickModel(value: string) {
    const label =
        shownOptions.value.find((o) => o.value === value)?.label ?? value;
    const [runtime, provider, model] = value.split('::');
    const switching = runtime !== props.agent?.runtime;
    router.patch(
        `${props.base}/agent`,
        runtime === 'laravel-ai'
            ? { runtime, provider, model }
            : { runtime, model: model || null },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () =>
                toast.success(
                    switching
                        ? `Now running on ${RUNTIME_NAMES[runtime] ?? 'the factory agent'} with ${label}. It applies from your next message.`
                        : `Now using ${label}. It applies from your next message.`,
                ),
            onError: (errors) =>
                toast.error(
                    String(
                        Object.values(errors)[0] ??
                            'Could not switch the model.',
                    ),
                ),
        },
    );
}

const switchTo = (choice: Choice) =>
    router.patch(
        `${props.base}/agent`,
        { provider: choice.provider, model: choice.id },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () =>
                toast.success(
                    `Now using ${choice.id}. It applies from your next message.`,
                ),
            onError: (errors) =>
                toast.error(
                    String(
                        Object.values(errors)[0] ??
                            'Could not switch the model.',
                    ),
                ),
        },
    );

// Enter sends, Shift+Enter adds a line. Skip while an IME is composing text.
const onEnter = (event: KeyboardEvent) => {
    if (event.shiftKey || event.isComposing) return;
    event.preventDefault();
    send();
};

const send = () => {
    if (!canSend.value || !props.conversation) return;
    router.post(
        `${props.base}/conversations/${props.conversation.id}/messages`,
        {
            message: text.value.trim(),
            images: attached.value.map((a) => a.file),
        },
        {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                text.value = '';
                clearAttached();
            },
        },
    );
};

const startDraft = (m: ChatMessage) => {
    draft.value = { title: plainTitle(m.content), description: m.content };
};

const copy = (m: ChatMessage) => navigator.clipboard?.writeText(m.content);

const cited = (c: FileCitation) =>
    `${c.path.split('/').pop()}${c.start ? `:${c.start}${c.end ? `–${c.end}` : ''}` : ''}`;

const createWorkItem = () => {
    if (!draft.value || !props.conversation) return;
    router.post(
        `${props.base}/conversations/${props.conversation.id}/work-items`,
        draft.value,
        {
            onSuccess: () => (draft.value = null),
        },
    );
};

watch(
    () => [
        props.conversation?.messages.length,
        props.conversation?.turn_status,
    ],
    () =>
        nextTick(() => list.value?.scrollTo({ top: list.value.scrollHeight })),
    { immediate: true },
);
</script>

<template>
    <section
        class="relative z-10 flex min-h-0 flex-col border-l bg-background"
        aria-label="Agent"
    >
        <header class="flex flex-col gap-2 border-b px-4 py-3">
            <NavBar bar="agent" class="text-sm">
                <template #title>
                    <span class="flex min-w-0 items-center gap-2">
                        <span class="truncate font-semibold">{{
                            agent?.name ?? 'No agent'
                        }}</span>
                        <span
                            v-if="agent"
                            class="shrink-0 rounded border px-1.5 text-[11px] text-muted-foreground"
                            data-testid="agent-role"
                            >{{
                                agent.role === 'lead' ? 'Lead' : agent.handle
                            }}</span
                        >
                    </span>
                </template>
            </NavBar>
            <p
                v-if="agent?.lane"
                class="line-clamp-2 text-xs text-muted-foreground"
                :title="agent.lane"
            >
                {{ agent.lane }}
            </p>
            <div class="flex gap-2">
                <ConversationPicker
                    v-if="conversations.length"
                    :conversations="conversations"
                    :current-id="conversation?.id ?? null"
                    @select="open"
                />
                <Button
                    size="sm"
                    variant="outline"
                    :disabled="!agent"
                    @click="start"
                    >New</Button
                >
                <Button
                    v-if="conversation && canManage"
                    size="sm"
                    variant="ghost"
                    :disabled="thinking"
                    aria-label="Delete this conversation"
                    title="Delete this conversation"
                    @click="removeConversation"
                    ><Trash2 class="size-4"
                /></Button>
            </div>
        </header>

        <ContextBar
            v-if="context && context.bar === 'inline'"
            :context="context"
            class="border-b"
        />

        <div ref="list" class="min-h-0 flex-1 space-y-4 overflow-y-auto p-4">
            <p v-if="!conversation" class="text-sm text-muted-foreground">
                Press New to talk to
                {{ agent?.name ?? "this factory's agent" }}, or pick a starter
                on the left.
            </p>

            <div
                v-for="m in shownMessages"
                :key="m.id"
                class="space-y-1 text-sm"
            >
                <div class="text-xs text-muted-foreground">
                    {{ m.author }}
                    <time
                        v-if="m.at"
                        :datetime="m.at"
                        :title="new Date(m.at).toLocaleString()"
                        class="ml-1.5 opacity-70"
                        >{{ stamp(m.at) }}</time
                    >
                </div>

                <template v-if="m.role === 'user'">
                    <div v-if="m.images.length" class="flex flex-wrap gap-2">
                        <button
                            v-for="img in m.images"
                            :key="img.url"
                            type="button"
                            class="overflow-hidden rounded-md border"
                            :aria-label="'View picture'"
                            @click="viewing = img"
                        >
                            <img
                                :src="img.url"
                                alt="Attached picture"
                                loading="lazy"
                                class="max-h-32 max-w-full object-cover"
                            />
                        </button>
                    </div>
                    <TeamNotes
                        v-if="m.notes?.length"
                        :notes="m.notes"
                        :room="m.room"
                        :lines="chatLines"
                        @open="openRoom"
                    />
                    <details
                        v-else-if="m.content && m.job"
                        class="rounded-lg border px-3 py-2"
                        data-testid="job-run"
                    >
                        <summary class="cursor-pointer text-xs">
                            <span
                                class="mr-2 rounded bg-primary/15 px-1.5 py-0.5 font-medium text-primary"
                                >Job {{ m.job }}</span
                            ><span class="text-muted-foreground">{{
                                m.content.split('\n')[0].slice(0, 80)
                            }}</span>
                        </summary>
                        <div class="mt-2 text-xs text-muted-foreground">
                            <MarkdownContent :source="m.content" />
                        </div>
                    </details>
                    <div
                        v-else-if="m.content && m.subagent"
                        class="rounded-lg bg-muted px-3 py-2"
                    >
                        <ClampedBlock :lines="chatLines">
                            <MarkdownContent :source="m.content" />
                        </ClampedBlock>
                    </div>
                    <button
                        v-if="m.room && !m.notes?.length"
                        class="text-xs text-muted-foreground underline hover:text-foreground"
                        @click="openRoom(m.room)"
                    >
                        Open {{ m.room }}
                    </button>
                    <div
                        v-if="m.reply"
                        class="space-y-1 rounded-lg bg-primary/10 px-3 py-2"
                        data-testid="person-reply"
                    >
                        <div class="text-xs text-muted-foreground">
                            {{ m.reply.title }}
                        </div>
                        <div class="text-muted-foreground">
                            {{ m.reply.asked }}
                        </div>
                        <div
                            v-if="m.reply.answer"
                            class="font-medium whitespace-pre-wrap"
                        >
                            {{ m.reply.answer }}
                        </div>
                    </div>
                    <div
                        v-else-if="m.content && !m.subagent"
                        class="rounded-lg bg-primary/10 px-3 py-2"
                    >
                        <ClampedBlock :lines="chatLines">
                            <div class="whitespace-pre-wrap">
                                {{ m.content }}
                            </div>
                        </ClampedBlock>
                    </div>
                </template>

                <template v-else>
                    <ToolActivity v-if="m.tools.length" :tools="m.tools" />
                    <div
                        v-if="textToolCall(m.content)"
                        class="space-y-1.5 rounded-lg border border-dashed border-amber-500/50 bg-muted px-3 py-2"
                        data-testid="text-tool-call"
                    >
                        <div class="text-xs text-muted-foreground">
                            <code class="font-mono">{{
                                textToolCall(m.content)!.tool
                            }}</code>
                            <template v-if="textToolCall(m.content)!.to">
                                to {{ textToolCall(m.content)!.to }}</template
                            >
                            <template v-if="textToolCall(m.content)!.where">
                                in
                                {{ textToolCall(m.content)!.where }}</template
                            >
                            <span class="text-amber-600">
                                · written as text, not sent</span
                            >
                        </div>
                        <ClampedBlock :lines="chatLines">
                            <MarkdownContent
                                v-if="textToolCall(m.content)!.text"
                                :source="textToolCall(m.content)!.text!"
                            />
                            <pre v-else class="text-xs whitespace-pre-wrap">{{
                                JSON.stringify(
                                    textToolCall(m.content)!.input,
                                    null,
                                    2,
                                )
                            }}</pre>
                        </ClampedBlock>
                    </div>
                    <div
                        v-else-if="m.content"
                        class="rounded-lg bg-muted px-3 py-2"
                    >
                        <ClampedBlock :lines="chatLines">
                            <MarkdownContent :source="m.content" />
                        </ClampedBlock>
                    </div>
                    <p
                        v-if="m.citations.length"
                        class="flex flex-wrap items-center gap-1 text-[11px] text-muted-foreground"
                    >
                        <span
                            >{{ m.citations.length }} file reference{{
                                m.citations.length === 1 ? '' : 's'
                            }}</span
                        >
                        <code
                            v-for="c in m.citations"
                            :key="c.path + c.start + c.end"
                            :title="c.path"
                            class="rounded border px-1.5 py-0.5 font-mono"
                            >{{ cited(c) }}</code
                        >
                    </p>
                    <div
                        v-if="m.content"
                        class="flex gap-3 text-xs text-muted-foreground"
                    >
                        <button class="hover:text-foreground" @click="copy(m)">
                            Copy
                        </button>
                        <button
                            class="hover:text-foreground"
                            @click="startDraft(m)"
                        >
                            Create work item
                        </button>
                    </div>
                </template>
                <details
                    v-if="conversation?.compacted_through === m.id"
                    class="!mt-3 rounded-md border border-dashed px-3 py-2 text-xs text-muted-foreground"
                    data-testid="compaction-divider"
                >
                    <summary class="cursor-pointer">
                        Everything above was summarized to make room. The agent
                        now works from the summary.
                    </summary>
                    <MarkdownContent
                        v-if="conversation.summary"
                        :source="conversation.summary"
                        class="mt-2"
                    />
                </details>
            </div>

            <p
                v-if="conversation?.turn_status === 'stopping'"
                class="text-xs text-muted-foreground"
            >
                Stopping. The answer ends at its next step.
            </p>
            <div
                v-if="conversation?.turn_status === 'thinking'"
                class="text-sm"
            >
                <ModelLoadBar
                    v-if="modelLoad && modelLoad.status !== 'loaded'"
                    :load="modelLoad"
                    :offset="clockOffset"
                    class="mt-2"
                />
                <div v-else class="mt-2 text-xs text-muted-foreground">
                    {{ agent?.name ?? 'Agent' }} is thinking…
                </div>
            </div>

            <p
                v-if="conversation?.turn_status === 'failed'"
                class="rounded-lg border border-destructive/40 p-3 text-sm text-destructive"
            >
                The agent could not answer: {{ conversation.turn_error }}
            </p>
        </div>

        <!-- Approvals and questions the agents are waiting on, and what they removed without the person, where the person
             is looking: not in Settings. -->
        <div
            v-if="
                decisions?.length || approvals?.length || doneWithoutYou?.length
            "
            class="max-h-[45%] space-y-2 overflow-y-auto border-t p-3"
            data-testid="waiting-questions"
        >
            <ApprovalCard
                v-for="a in approvals"
                :key="`approval-${a.id}`"
                :base="base"
                :approval="a"
                :can-manage="canManage"
            />
            <DecisionCard
                v-for="d in decisions"
                :key="d.id"
                :base="base"
                :decision="d"
                :can-manage="canManage"
            />
            <DoneWithoutYouCard
                v-if="doneWithoutYou?.length"
                :base="base"
                :entries="doneWithoutYou"
                :can-manage="canManage"
            />
        </div>

        <form
            v-if="draft"
            class="space-y-2 border-t p-4 text-sm"
            @submit.prevent="createWorkItem"
        >
            <input
                v-model="draft.title"
                class="w-full rounded-md border bg-background px-2 py-1"
                aria-label="Work item title"
                required
            />
            <textarea
                v-model="draft.description"
                rows="4"
                class="w-full rounded-md border bg-background px-2 py-1"
                aria-label="Work item description"
            />
            <div class="flex gap-2">
                <Button type="submit" size="sm">Create work item</Button>
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    @click="draft = null"
                    >Cancel</Button
                >
            </div>
        </form>

        <form
            v-if="conversation"
            class="border-t p-4"
            :class="{
                'bg-primary/5 ring-2 ring-primary/40 ring-inset': dragOver,
            }"
            @submit.prevent="send"
            @dragover.prevent="dragOver = true"
            @dragleave="dragOver = false"
            @drop.prevent="onDrop"
        >
            <p v-if="errors.message" class="mb-2 text-xs text-destructive">
                {{ errors.message }}
            </p>
            <ul v-if="attached.length" class="mb-2 flex flex-wrap gap-2">
                <li v-for="(a, i) in attached" :key="a.url" class="relative">
                    <img
                        :src="a.url"
                        alt="Picture to send"
                        class="size-14 rounded-md border object-cover"
                    />
                    <button
                        type="button"
                        class="absolute -top-1.5 -right-1.5 rounded-full border bg-background p-0.5 text-muted-foreground hover:text-foreground"
                        aria-label="Remove picture"
                        @click="removeAttached(i)"
                    >
                        <X class="size-3" />
                    </button>
                </li>
            </ul>
            <div
                v-if="blind"
                class="mb-2 space-y-1.5 rounded-md border border-amber-500/50 p-2 text-xs"
            >
                <p class="text-amber-700 dark:text-amber-400">
                    This agent's model ({{ agent?.model }}) cannot see pictures.
                    Switch to one that can, or remove the picture.
                </p>
                <p v-if="visionChoices === null" class="text-muted-foreground">
                    Looking for models…
                </p>
                <ul v-if="visionChoices?.length" class="space-y-1">
                    <li
                        v-for="c in visionChoices.slice(0, 6)"
                        :key="c.provider + c.id"
                    >
                        <button
                            type="button"
                            class="flex w-full items-center justify-between gap-2 rounded-md border px-2 py-1 text-left hover:bg-muted disabled:cursor-not-allowed disabled:opacity-60"
                            :disabled="!canManage"
                            :title="
                                canManage
                                    ? `Use ${c.id}`
                                    : 'Only a project owner can change the model'
                            "
                            @click="switchTo(c)"
                        >
                            <span class="min-w-0 truncate font-mono"
                                >{{ c.provider }} · {{ c.id }}</span
                            >
                            <span class="shrink-0 text-muted-foreground">
                                {{
                                    c.loaded
                                        ? 'loaded'
                                        : c.loaded === false
                                          ? 'loads on first use'
                                          : ''
                                }}{{ c.tools ? ' · tools' : '' }}
                            </span>
                        </button>
                    </li>
                </ul>
                <p v-else-if="visionChoices" class="text-muted-foreground">
                    No available model reports picture support. Load one in LM
                    Studio or Ollama, or use a hosted provider in Settings,
                    Model.
                </p>
                <p
                    v-if="visionChoices?.length && !canManage"
                    class="text-muted-foreground"
                >
                    Ask a project owner to switch the model.
                </p>
            </div>
            <textarea
                v-model="text"
                rows="3"
                class="w-full rounded-md border bg-background px-3 py-2 text-sm"
                :placeholder="`Message ${agent?.name ?? 'the agent'}. Paste or drop pictures here (Enter to send, Shift+Enter for a new line)`"
                id="message-box"
                aria-label="Message"
                @paste="onPaste"
                @keydown.enter="onEnter"
            />
            <div class="mt-2 flex items-center justify-between">
                <button
                    type="button"
                    class="flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground"
                    :disabled="attached.length >= MAX_IMAGES"
                    @click="picker?.click()"
                >
                    <Paperclip class="size-4" /> Attach
                </button>
                <input
                    ref="picker"
                    type="file"
                    accept="image/png,image/jpeg,image/gif,image/webp"
                    multiple
                    class="hidden"
                    aria-label="Attach pictures"
                    @change="onPick"
                />
                <ModelPicker
                    v-if="agent && canManage"
                    :options="shownOptions"
                    :current="currentModel"
                    :label="modelLabel"
                    :disabled="thinking"
                    @select="pickModel"
                />
                <span
                    v-else-if="agent"
                    class="mx-2 min-w-0 flex-1 truncate text-right text-xs text-muted-foreground"
                    :title="modelLabel"
                    data-testid="agent-model"
                    >{{ modelLabel }}</span
                >
                <span class="flex shrink-0 gap-2">
                    <Button
                        v-if="thinking"
                        type="button"
                        size="sm"
                        variant="outline"
                        :disabled="conversation?.turn_status === 'stopping'"
                        title="Stop this answer"
                        @click="stop"
                        ><Square class="size-3" /> Stop</Button
                    >
                    <Button type="submit" size="sm" :disabled="!canSend"
                        >Send</Button
                    >
                </span>
            </div>
        </form>

        <Dialog
            :open="!!viewing"
            @update:open="(open: boolean) => !open && (viewing = null)"
        >
            <DialogContent class="sm:max-w-3xl">
                <DialogTitle class="sr-only">Picture</DialogTitle>
                <img
                    v-if="viewing"
                    :src="viewing.url"
                    alt="Attached picture"
                    class="mx-auto max-h-[80vh] rounded-md"
                />
            </DialogContent>
        </Dialog>
        <p
            v-if="errors.conversation || errors.run"
            class="border-t p-3 text-xs text-destructive"
        >
            {{ errors.conversation || errors.run }}
        </p>
    </section>
</template>
