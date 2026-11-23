<script setup lang="ts">
import { useEventListener } from '@vueuse/core';
import { computed, nextTick, ref, watch } from 'vue';
import { ago } from '@/lib/time';
import type { ConversationSummary } from '@/types/factory';

const props = defineProps<{
    conversations: ConversationSummary[];
    currentId: string | null;
}>();
const emit = defineEmits<{ select: [id: string] }>();

const open = ref(false);
const query = ref('');
const active = ref(0);
const root = ref<HTMLElement>();
const search = ref<HTMLInputElement>();
const list = ref<HTMLElement>();

const current = computed(() =>
    props.conversations.find((c) => c.id === props.currentId),
);
const matches = computed(() => {
    const q = query.value.trim().toLowerCase();

    return q
        ? props.conversations.filter((c) => c.title.toLowerCase().includes(q))
        : props.conversations;
});

const day = (iso: string | null) => {
    if (!iso) return 'Older';
    const days = Math.floor(
        (new Date().setHours(0, 0, 0, 0) - new Date(iso).setHours(0, 0, 0, 0)) /
            86_400_000,
    );

    return days <= 0
        ? 'Today'
        : days === 1
          ? 'Yesterday'
          : days < 7
            ? 'This week'
            : 'Older';
};
// The same order as the list the server sent (newest first), with a heading where the day changes.
const rows = computed(() =>
    matches.value.map((c, index) => ({
        c,
        index,
        heading:
            index === 0 || day(matches.value[index - 1].at) !== day(c.at)
                ? day(c.at)
                : null,
    })),
);

const show = async () => {
    open.value = true;
    query.value = '';
    active.value = Math.max(
        0,
        props.conversations.findIndex((c) => c.id === props.currentId),
    );
    await nextTick();
    search.value?.focus();
};
const close = () => (open.value = false);
const choose = (c: ConversationSummary) => {
    close();
    if (c.id !== props.currentId) emit('select', c.id);
};

const onKey = (event: KeyboardEvent) => {
    if (event.key === 'Escape') return close();
    if (event.key === 'Enter') {
        event.preventDefault();
        const picked = matches.value[active.value];
        if (picked) choose(picked);

        return;
    }
    if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
    event.preventDefault();
    const last = Math.max(0, matches.value.length - 1);
    active.value =
        event.key === 'ArrowDown'
            ? Math.min(last, active.value + 1)
            : Math.max(0, active.value - 1);
    nextTick(() =>
        list.value
            ?.querySelector('[data-active="true"]')
            ?.scrollIntoView({ block: 'nearest' }),
    );
};

watch(query, () => (active.value = 0));
useEventListener(document, 'pointerdown', (event: PointerEvent) => {
    if (open.value && root.value && !root.value.contains(event.target as Node))
        close();
});
</script>

<template>
    <div ref="root" class="relative min-w-0 flex-1">
        <button
            type="button"
            class="flex w-full items-center justify-between gap-2 rounded-md border bg-background px-2 py-1 text-left text-sm"
            aria-haspopup="listbox"
            :aria-expanded="open"
            aria-label="Conversation"
            @click="open ? close() : show()"
        >
            <span class="truncate">{{
                current?.title ?? 'Choose a conversation'
            }}</span>
            <span class="shrink-0 text-xs text-muted-foreground"
                >{{ conversations.length }} ▾</span
            >
        </button>

        <div
            v-if="open"
            class="absolute z-50 mt-1 w-full min-w-64 rounded-md border bg-popover text-popover-foreground shadow-md"
            @keydown="onKey"
        >
            <input
                ref="search"
                v-model="query"
                type="search"
                placeholder="Search conversations"
                aria-label="Search conversations"
                class="w-full rounded-t-md border-b bg-transparent px-3 py-2 text-sm outline-none"
            />
            <ul ref="list" role="listbox" class="max-h-72 overflow-y-auto py-1">
                <li
                    v-if="!matches.length"
                    class="px-3 py-2 text-sm text-muted-foreground"
                >
                    No conversation matches "{{ query }}".
                </li>
                <template v-for="row in rows" :key="row.c.id">
                    <li
                        v-if="row.heading"
                        class="px-3 pt-2 pb-1 text-[11px] font-medium tracking-wider text-muted-foreground uppercase"
                    >
                        {{ row.heading }}
                    </li>
                    <li
                        role="option"
                        :aria-selected="row.c.id === currentId"
                        :data-active="row.index === active"
                        class="flex cursor-pointer items-center gap-2 px-3 py-1.5 text-sm"
                        :class="[
                            row.index === active ? 'bg-muted' : '',
                            row.c.id === currentId ? 'font-medium' : '',
                        ]"
                        @click="choose(row.c)"
                        @mousemove="active = row.index"
                    >
                        <span class="min-w-0 flex-1 truncate">{{
                            row.c.title
                        }}</span>
                        <span
                            v-if="row.c.turn_status === 'thinking'"
                            class="shrink-0 text-xs text-amber-500"
                            >working</span
                        >
                        <span
                            v-else-if="row.c.turn_status === 'failed'"
                            class="shrink-0 text-xs text-destructive"
                            >failed</span
                        >
                        <span class="shrink-0 text-xs text-muted-foreground">{{
                            ago(row.c.at)
                        }}</span>
                    </li>
                </template>
            </ul>
            <p
                v-if="query && matches.length"
                class="border-t px-3 py-1 text-xs text-muted-foreground"
            >
                {{ matches.length }} of {{ conversations.length }}
            </p>
        </div>
    </div>
</template>
