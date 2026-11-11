<script setup lang="ts">
import { useEventListener } from '@vueuse/core';
import { computed, nextTick, ref, watch } from 'vue';

export type ModelOption = { value: string; label: string; group?: string };

const props = defineProps<{ options: ModelOption[]; current: string; label: string; disabled?: boolean }>();
const emit = defineEmits<{ select: [value: string] }>();

const open = ref(false);
const query = ref('');
const active = ref(0);
const root = ref<HTMLElement>();
const search = ref<HTMLInputElement>();
const list = ref<HTMLElement>();

// Every typed word must appear in the provider or the model name, so "ollama gemma" finds gemma under ollama.
const matches = computed(() => {
    const words = query.value.toLowerCase().split(/\s+/).filter(Boolean);

    return words.length ? props.options.filter((o) => words.every((w) => `${o.group ?? ''} ${o.label}`.toLowerCase().includes(w))) : props.options;
});
// The options keep their order, with a heading wherever the provider changes.
const rows = computed(() => matches.value.map((o, index) => ({ o, index, heading: o.group && (index === 0 || matches.value[index - 1].group !== o.group) ? o.group : null })));

const show = async () => {
    if (props.disabled) return;
    open.value = true;
    query.value = '';
    active.value = Math.max(0, props.options.findIndex((o) => o.value === props.current));
    await nextTick();
    search.value?.focus();
    list.value?.querySelector('[data-active="true"]')?.scrollIntoView({ block: 'nearest' });
};
const close = () => (open.value = false);
const choose = (o: ModelOption) => {
    close();
    if (o.value !== props.current) emit('select', o.value);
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
    active.value = event.key === 'ArrowDown' ? Math.min(last, active.value + 1) : Math.max(0, active.value - 1);
    nextTick(() => list.value?.querySelector('[data-active="true"]')?.scrollIntoView({ block: 'nearest' }));
};

watch(query, () => (active.value = 0));
useEventListener(document, 'pointerdown', (event: PointerEvent) => {
    if (open.value && root.value && !root.value.contains(event.target as Node)) close();
});
</script>

<template>
    <div ref="root" class="relative mx-2 min-w-0 flex-1">
        <button
            type="button"
            class="flex w-full items-center justify-end gap-1 rounded-md px-2 py-1 text-xs text-muted-foreground hover:bg-muted disabled:cursor-not-allowed disabled:opacity-60"
            aria-haspopup="listbox"
            :aria-expanded="open"
            aria-label="Model"
            data-testid="agent-model"
            :title="label"
            :disabled="disabled"
            @click="open ? close() : show()"
        >
            <span class="truncate">{{ label }}</span>
            <span class="shrink-0">▴</span>
        </button>

        <div v-if="open" class="absolute bottom-full right-0 z-50 mb-1 w-80 max-w-[90vw] rounded-md border bg-popover text-popover-foreground shadow-md" @keydown="onKey">
            <ul ref="list" role="listbox" aria-label="Models" class="max-h-72 overflow-y-auto py-1">
                <li v-if="!matches.length" class="px-3 py-2 text-sm text-muted-foreground">No model matches "{{ query }}".</li>
                <template v-for="row in rows" :key="row.o.value">
                    <li v-if="row.heading" class="px-3 pb-1 pt-2 text-[11px] font-medium uppercase tracking-wider text-muted-foreground">{{ row.heading }}</li>
                    <li
                        role="option"
                        :aria-selected="row.o.value === current"
                        :data-active="row.index === active"
                        class="flex cursor-pointer items-center gap-2 px-3 py-1.5 text-sm"
                        :class="[row.index === active ? 'bg-muted' : '', row.o.value === current ? 'font-medium' : '']"
                        @click="choose(row.o)"
                        @mousemove="active = row.index"
                    >
                        <span class="min-w-0 flex-1 truncate" :title="row.o.label">{{ row.o.label }}</span>
                        <span v-if="row.o.value === current" class="shrink-0 text-xs text-muted-foreground">in use</span>
                    </li>
                </template>
            </ul>
            <input
                ref="search"
                v-model="query"
                type="search"
                placeholder="Search models"
                aria-label="Search models"
                class="w-full rounded-b-md border-t bg-transparent px-3 py-2 text-sm outline-none"
            />
            <p v-if="query && matches.length" class="border-t px-3 py-1 text-xs text-muted-foreground">{{ matches.length }} of {{ options.length }}</p>
        </div>
    </div>
</template>
