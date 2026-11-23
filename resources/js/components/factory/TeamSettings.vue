<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import MarkdownContent from '@/components/factory/MarkdownContent.vue';
import { Button } from '@/components/ui/button';
import { ago } from '@/lib/time';
import type { RoomSummary } from '@/types/factory';

// The Team section of settings: what the team calls you, every team conversation, and the rules for how the team talks.
const props = defineProps<{
    base: string;
    tab: 'collaboration' | 'conversations' | 'convo';
    canManage: boolean;
    collaboration?: { name: string; account: string };
    rooms?: RoomSummary[];
    conversationPrompt?: {
        text: string;
        custom: boolean;
        template: string;
        tokens: number;
    };
}>();
const emit = defineEmits<{ refresh: []; close: [] }>();

const done = (message: string) => ({
    preserveScroll: true,
    preserveState: true,
    onSuccess: () => {
        toast.success(message);
        emit('refresh');
    },
    onError: (e: Record<string, string>) =>
        toast.error(String(Object.values(e)[0] ?? 'Could not save that.')),
});

// --- collaboration
const name = ref('');
watch(
    () => props.collaboration,
    (c) => (name.value = c && c.name !== c.account ? c.name : ''),
    { immediate: true },
);
const saveName = () =>
    router.patch(
        `${props.base}/collaboration`,
        { name: name.value },
        done('Name saved.'),
    );

// --- conversations
type Shown = 'all' | 'active' | 'archived';
const shown = ref<Shown>('all');
const search = ref('');
const inView = (view: Shown) =>
    (props.rooms ?? []).filter(
        (r) =>
            view === 'all' ||
            (view === 'archived') === (r.status === 'archived'),
    );
const listed = computed(() => {
    const q = search.value.trim().toLowerCase();
    return inView(shown.value).filter(
        (r) =>
            !q ||
            [r.ref, r.title, r.last?.author ?? '', r.last?.text ?? ''].some(
                (s) => s.toLowerCase().includes(q),
            ),
    );
});
const openRoom = (r: RoomSummary) => {
    emit('close');
    router.get(props.base, { open: r.ref });
};
const setStatus = (r: RoomSummary, status: string) =>
    router.patch(
        `${props.base}/rooms/${r.ref}`,
        { status },
        done(status === 'archived' ? 'Archived.' : 'Back in the list.'),
    );

// --- conversation prompt
const editing = ref(false);
const draft = ref('');
const edit = () => {
    draft.value = props.conversationPrompt?.text ?? '';
    editing.value = true;
};
const savePrompt = (text: string) =>
    router.patch(
        `${props.base}/conversation-prompt`,
        { text },
        {
            ...done(
                text
                    ? 'Conversation prompt saved.'
                    : 'Back to the built-in text.',
            ),
            onFinish: () => (editing.value = false),
        },
    );
</script>

<template>
    <!-- Collaboration -->
    <div v-if="tab === 'collaboration'" class="space-y-3">
        <p class="text-muted-foreground">
            How the team refers to you. Your posts in conversations carry this
            name, and every agent reads it from its next request.
        </p>
        <form class="flex items-center gap-2" @submit.prevent="saveName">
            <label for="team-name" class="whitespace-nowrap">Your name</label>
            <input
                id="team-name"
                v-model="name"
                maxlength="40"
                :placeholder="collaboration?.account"
                class="min-w-0 flex-1 rounded-md border bg-background px-2 py-1"
            />
            <Button type="submit" size="sm">Save</Button>
        </form>
        <p class="text-xs text-muted-foreground">
            Empty shows you as {{ collaboration?.account }}, your account name.
        </p>
    </div>

    <!-- Conversations -->
    <div v-else-if="tab === 'conversations'" class="space-y-3">
        <p class="text-muted-foreground">
            Every conversation on the team. Archive takes one out of the lead's
            list. It stays here, and a new message brings it back.
        </p>
        <div class="flex flex-wrap items-center gap-2">
            <span
                class="flex overflow-hidden rounded-md border text-xs"
                role="group"
                aria-label="Filter conversations"
            >
                <button
                    v-for="[view, label] in [
                        ['all', 'All'],
                        ['active', 'Active'],
                        ['archived', 'Archived'],
                    ] as [Shown, string][]"
                    :key="view"
                    type="button"
                    :aria-pressed="shown === view"
                    class="px-2 py-0.5 not-first:border-l"
                    :class="
                        shown === view
                            ? 'bg-muted text-foreground'
                            : 'text-muted-foreground'
                    "
                    @click="shown = view"
                >
                    {{ label }}
                    <span class="tabular-nums">{{ inView(view).length }}</span>
                </button>
            </span>
            <input
                v-model="search"
                placeholder="Search titles and messages"
                class="min-w-0 flex-1 rounded-md border bg-background px-2 py-1"
                aria-label="Search conversations"
            />
        </div>
        <p v-if="!listed.length" class="text-muted-foreground">
            {{
                (rooms ?? []).length
                    ? 'None in this view.'
                    : 'No team conversations yet. Ask the lead to ping the team.'
            }}
        </p>
        <ul v-else class="divide-y rounded-md border">
            <li
                v-for="r in listed"
                :key="r.ref"
                class="flex items-start justify-between gap-3 px-3 py-2"
                data-testid="settings-room"
            >
                <span class="min-w-0">
                    <span class="block truncate"
                        ><span class="text-muted-foreground">{{ r.ref }}</span>
                        <strong class="ml-1">{{ r.title }}</strong></span
                    >
                    <span
                        class="mt-1 flex flex-wrap items-center gap-1 text-xs text-muted-foreground"
                    >
                        <span
                            v-for="m in r.members"
                            :key="m.handle"
                            class="rounded border px-1.5 py-0.5"
                            >{{ m.name }}</span
                        >
                        <span
                            >{{ r.status }}, {{ r.group ? 'group' : 'direct' }},
                            {{ r.count }} message{{ r.count === 1 ? '' : 's' }},
                            {{ ago(r.at) }}</span
                        >
                    </span>
                    <span
                        v-if="r.last"
                        class="mt-1 block truncate text-xs text-muted-foreground"
                        >{{ r.last.author }}: {{ r.last.text }}</span
                    >
                </span>
                <span class="flex shrink-0 flex-col items-end gap-1">
                    <Button size="sm" variant="ghost" @click="openRoom(r)"
                        >Open</Button
                    >
                    <Button
                        v-if="canManage"
                        size="sm"
                        variant="ghost"
                        @click="
                            setStatus(
                                r,
                                r.status === 'archived' ? 'open' : 'archived',
                            )
                        "
                        >{{
                            r.status === 'archived' ? 'Restore' : 'Archive'
                        }}</Button
                    >
                </span>
            </li>
        </ul>
    </div>

    <!-- Conversation prompt -->
    <div v-else class="space-y-3">
        <div class="flex items-start justify-between gap-3">
            <p class="text-muted-foreground">
                How the team talks: when each member responds, mentions, short
                messages. One place, in every member's system prompt.
            </p>
            <span v-if="canManage" class="flex shrink-0 gap-1">
                <Button
                    size="sm"
                    :variant="editing ? 'ghost' : 'outline'"
                    @click="editing = false"
                    >Read</Button
                >
                <Button
                    size="sm"
                    :variant="editing ? 'outline' : 'ghost'"
                    @click="edit"
                    >Edit</Button
                >
            </span>
        </div>
        <p class="text-xs text-muted-foreground" data-testid="convo-source">
            {{
                conversationPrompt?.custom
                    ? 'Edited for this factory'
                    : conversationPrompt?.template
            }}, about {{ conversationPrompt?.tokens ?? 0 }} tokens
        </p>
        <form
            v-if="editing"
            class="space-y-2"
            @submit.prevent="savePrompt(draft)"
        >
            <textarea
                v-model="draft"
                rows="18"
                maxlength="8000"
                class="w-full rounded-md border bg-background p-2 font-mono text-xs"
                aria-label="Conversation prompt"
            />
            <p class="text-xs text-muted-foreground">
                <code v-pre>{{ team_name }}</code
                >, <code v-pre>{{ member_handle }}</code> and
                <code v-pre>{{ member_role }}</code> are filled in for each
                member.
            </p>
            <span class="flex gap-2">
                <Button type="submit" size="sm">Save</Button>
                <Button
                    v-if="conversationPrompt?.custom"
                    type="button"
                    size="sm"
                    variant="ghost"
                    @click="savePrompt('')"
                    >Back to the built-in text</Button
                >
            </span>
        </form>
        <div v-else class="rounded-md border p-3">
            <MarkdownContent :source="conversationPrompt?.text ?? ''" />
        </div>
    </div>
</template>
