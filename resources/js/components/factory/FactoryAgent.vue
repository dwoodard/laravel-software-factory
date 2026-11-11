<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { nextTick, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import ContextBar from '@/components/factory/ContextBar.vue';
import MarkdownContent from '@/components/factory/MarkdownContent.vue';
import ToolActivity from '@/components/factory/ToolActivity.vue';
import { plainTitle } from '@/lib/markdown';
import type { AgentSummary, ChatMessage, FileCitation, ContextInfo, Conversation, ConversationSummary } from '@/types/factory';

const props = defineProps<{
    base: string;
    agent: AgentSummary | null;
    conversations: ConversationSummary[];
    conversation: Conversation | null;
    errors: Record<string, string>;
    context: ContextInfo | null;
}>();

const text = ref('');
const draft = ref<{ title: string; description: string } | null>(null);
const list = ref<HTMLElement>();

const open = (id: string) => router.get(props.base, { conversation: id }, { preserveScroll: true });
const start = () => router.post(`${props.base}/conversations`);

const send = () => {
    const message = text.value.trim();
    if (!message || !props.conversation || props.conversation.turn_status === 'thinking') return;
    router.post(
        `${props.base}/conversations/${props.conversation.id}/messages`,
        { message },
        { preserveScroll: true, onSuccess: () => (text.value = '') },
    );
};

const startDraft = (m: ChatMessage) => {
    draft.value = { title: plainTitle(m.content), description: m.content };
};

const copy = (m: ChatMessage) => navigator.clipboard?.writeText(m.content);

const cited = (c: FileCitation) => `${c.path.split('/').pop()}${c.start ? `:${c.start}${c.end ? `–${c.end}` : ''}` : ''}`;

const createWorkItem = () => {
    if (!draft.value || !props.conversation) return;
    router.post(`${props.base}/conversations/${props.conversation.id}/work-items`, draft.value, {
        onSuccess: () => (draft.value = null),
    });
};

watch(
    () => [props.conversation?.messages.length, props.conversation?.turn_status],
    () => nextTick(() => list.value?.scrollTo({ top: list.value.scrollHeight })),
    { immediate: true },
);
</script>

<template>
    <section class="flex min-h-0 flex-col border-l" aria-label="Agent">
        <header class="flex flex-col gap-2 border-b px-4 py-3">
            <div class="flex items-center justify-between text-sm">
                <span class="font-semibold">{{ agent?.name ?? 'No agent' }}</span>
                <span class="text-xs text-muted-foreground">
                    <template v-if="conversation?.turn_status === 'thinking'">working…</template>
                    <template v-else-if="conversation?.turn_status === 'failed'">failed</template>
                    <template v-else>idle</template>
                </span>
            </div>
            <div class="flex gap-2">
                <select
                    v-if="conversations.length"
                    class="min-w-0 flex-1 rounded-md border bg-background px-2 py-1 text-sm"
                    :value="conversation?.id"
                    aria-label="Conversation"
                    @change="open(($event.target as HTMLSelectElement).value)"
                >
                    <option v-for="c in conversations" :key="c.id" :value="c.id">{{ c.title }}</option>
                </select>
                <Button size="sm" variant="outline" :disabled="!agent" @click="start">New</Button>
            </div>
        </header>

        <ContextBar v-if="context && context.bar === 'inline'" :context="context" class="border-b" />

        <div ref="list" class="min-h-0 flex-1 space-y-4 overflow-y-auto p-4">
            <p v-if="!conversation" class="text-sm text-muted-foreground">
                Start a conversation to talk to this factory's agent.
            </p>

            <div v-for="m in conversation?.messages ?? []" :key="m.id" class="space-y-1 text-sm">
                <div class="text-xs text-muted-foreground">{{ m.author }}</div>

                <template v-if="m.role === 'user'">
                    <div class="rounded-lg bg-primary/10 px-3 py-2 whitespace-pre-wrap">{{ m.content }}</div>
                </template>

                <template v-else>
                    <ToolActivity v-if="m.tools.length" :tools="m.tools" />
                    <div v-if="m.content" class="rounded-lg bg-muted px-3 py-2">
                        <MarkdownContent :source="m.content" />
                    </div>
                    <p v-if="m.citations.length" class="flex flex-wrap items-center gap-1 text-[11px] text-muted-foreground">
                        <span>{{ m.citations.length }} file reference{{ m.citations.length === 1 ? '' : 's' }}</span>
                        <code v-for="c in m.citations" :key="c.path + c.start + c.end" :title="c.path" class="rounded border px-1.5 py-0.5 font-mono">{{ cited(c) }}</code>
                    </p>
                    <div v-if="m.content" class="flex gap-3 text-xs text-muted-foreground">
                        <button class="hover:text-foreground" @click="copy(m)">Copy</button>
                        <button class="hover:text-foreground" @click="startDraft(m)">Create work item</button>
                    </div>
                </template>
            </div>

            <div v-if="conversation?.turn_status === 'thinking'" class="text-sm">
                <template v-if="conversation.pending_input">
                    <div class="mb-1 text-xs text-muted-foreground">You</div>
                    <div class="rounded-lg bg-primary/10 px-3 py-2 whitespace-pre-wrap">{{ conversation.pending_input }}</div>
                </template>
                <div class="mt-2 text-xs text-muted-foreground">Agent is thinking…</div>
            </div>

            <p v-if="conversation?.turn_status === 'failed'" class="rounded-lg border border-destructive/40 p-3 text-sm text-destructive">
                The agent could not answer: {{ conversation.turn_error }}
            </p>
        </div>

        <form v-if="draft" class="space-y-2 border-t p-4 text-sm" @submit.prevent="createWorkItem">
            <input v-model="draft.title" class="w-full rounded-md border bg-background px-2 py-1" aria-label="Work item title" required />
            <textarea v-model="draft.description" rows="4" class="w-full rounded-md border bg-background px-2 py-1" aria-label="Work item description" />
            <div class="flex gap-2">
                <Button type="submit" size="sm">Create work item</Button>
                <Button type="button" size="sm" variant="ghost" @click="draft = null">Cancel</Button>
            </div>
        </form>

        <form v-if="conversation" class="border-t p-4" @submit.prevent="send">
            <p v-if="errors.message" class="mb-2 text-xs text-destructive">{{ errors.message }}</p>
            <textarea
                v-model="text"
                rows="3"
                class="w-full rounded-md border bg-background px-3 py-2 text-sm"
                placeholder="Message the agent (Cmd+Enter to send)"
                id="message-box"
                aria-label="Message"
                @keydown.meta.enter.prevent="send"
                @keydown.ctrl.enter.prevent="send"
            />
            <div class="mt-2 flex justify-end">
                <Button type="submit" size="sm" :disabled="!text.trim() || conversation.turn_status === 'thinking'">Send</Button>
            </div>
        </form>
        <p v-if="errors.conversation || errors.run" class="border-t p-3 text-xs text-destructive">
            {{ errors.conversation || errors.run }}
        </p>
    </section>
</template>
