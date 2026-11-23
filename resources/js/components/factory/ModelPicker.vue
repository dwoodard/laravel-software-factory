<script setup lang="ts">
import { useEventListener } from '@vueuse/core';
import { computed, nextTick, ref, watch } from 'vue';

export type ModelOption = { value: string; label: string; group?: string };

const props = defineProps<{
    options: ModelOption[];
    current: string;
    label: string;
    disabled?: boolean;
}>();
const emit = defineEmits<{ select: [value: string] }>();

const open = ref(false);
const query = ref('');
const active = ref(0);
// The provider chosen with the chips ('' means all of them).
const provider = ref('');
const root = ref<HTMLElement>();
const search = ref<HTMLInputElement>();
const list = ref<HTMLElement>();

// Every typed word must appear in the provider or the model name, so "ollama gemma" finds gemma under ollama.
const byQuery = computed(() => {
    const words = query.value.toLowerCase().split(/\s+/).filter(Boolean);

    return words.length
        ? props.options.filter((o) =>
              words.every((w) =>
                  `${o.group ?? ''} ${o.label}`.toLowerCase().includes(w),
              ),
          )
        : props.options;
});
const matches = computed(() =>
    provider.value
        ? byQuery.value.filter((o) => o.group === provider.value)
        : byQuery.value,
);
// One chip per provider, in the order the options came, each with how many of its models match the typed words.
const providers = computed(() => {
    const names = [
        ...new Set(
            props.options.map((o) => o.group).filter((g): g is string => !!g),
        ),
    ];

    return names.map((name) => ({
        name,
        count: byQuery.value.filter((o) => o.group === name).length,
    }));
});
// The options keep their order, with a heading wherever the provider changes.
const rows = computed(() =>
    matches.value.map((o, index) => ({
        o,
        index,
        heading:
            o.group &&
            (index === 0 || matches.value[index - 1].group !== o.group)
                ? o.group
                : null,
    })),
);

// The search box takes focus as soon as the list is drawn, so typing starts right away. It is tried again on the next frame
// in case the click that opened the list was still moving focus.
const focusSearch = () => {
    search.value?.focus({ preventScroll: true });
    requestAnimationFrame(() => search.value?.focus({ preventScroll: true }));
};
watch(open, (isOpen) => isOpen && focusSearch(), { flush: 'post' });

const show = async (typed = '') => {
    if (props.disabled) return;
    open.value = true;
    query.value = typed;
    provider.value = '';
    active.value = Math.max(
        0,
        props.options.findIndex((o) => o.value === props.current),
    );
    await nextTick();
    list.value
        ?.querySelector('[data-active="true"]')
        ?.scrollIntoView({ block: 'nearest' });
};
// Picking a provider hands focus back to the search, so typing can continue without a click.
const pickProvider = (name: string) => {
    provider.value = provider.value === name ? '' : name;
    search.value?.focus({ preventScroll: true });
};

// A letter typed while the button has focus opens the list with that letter already in the search.
const onButtonKey = (event: KeyboardEvent) => {
    if (
        open.value ||
        event.metaKey ||
        event.ctrlKey ||
        event.altKey ||
        event.key.length !== 1 ||
        event.key === ' '
    )
        return;
    event.preventDefault();
    void show(event.key);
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

watch([query, provider], () => (active.value = 0));
useEventListener(document, 'pointerdown', (event: PointerEvent) => {
    if (open.value && root.value && !root.value.contains(event.target as Node))
        close();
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
            @keydown="onButtonKey"
        >
            <span class="truncate">{{ label }}</span>
            <span class="shrink-0">▴</span>
        </button>

        <div
            v-if="open"
            class="absolute right-0 bottom-full z-50 mb-1 w-80 max-w-[90vw] rounded-md border bg-popover text-popover-foreground shadow-md"
            @keydown="onKey"
        >
            <div
                v-if="providers.length > 1"
                class="flex flex-wrap gap-1 border-b px-2 py-1.5"
                role="group"
                aria-label="Filter by provider"
            >
                <button
                    type="button"
                    class="rounded-full border px-2 py-0.5 text-xs"
                    :class="
                        provider === ''
                            ? 'border-primary bg-primary/10 font-medium'
                            : 'text-muted-foreground hover:bg-muted'
                    "
                    :aria-pressed="provider === ''"
                    @mousedown.prevent
                    @click="pickProvider('')"
                >
                    All
                    <span class="text-muted-foreground">{{
                        byQuery.length
                    }}</span>
                </button>
                <button
                    v-for="p in providers"
                    :key="p.name"
                    type="button"
                    class="rounded-full border px-2 py-0.5 text-xs"
                    :class="[
                        provider === p.name
                            ? 'border-primary bg-primary/10 font-medium'
                            : 'text-muted-foreground hover:bg-muted',
                        p.count === 0 && provider !== p.name
                            ? 'opacity-50'
                            : '',
                    ]"
                    :aria-pressed="provider === p.name"
                    @mousedown.prevent
                    @click="pickProvider(p.name)"
                >
                    {{ p.name }}
                    <span class="text-muted-foreground">{{ p.count }}</span>
                </button>
            </div>
            <ul
                ref="list"
                role="listbox"
                aria-label="Models"
                class="max-h-72 overflow-y-auto py-1"
            >
                <li
                    v-if="!matches.length"
                    class="px-3 py-2 text-sm text-muted-foreground"
                >
                    No model matches{{ query ? ` "${query}"` : ''
                    }}{{ provider ? ` in ${provider}` : '' }}.
                </li>
                <template v-for="row in rows" :key="row.o.value">
                    <li
                        v-if="row.heading"
                        class="px-3 pt-2 pb-1 text-[11px] font-medium tracking-wider text-muted-foreground uppercase"
                    >
                        {{ row.heading }}
                    </li>
                    <li
                        role="option"
                        :aria-selected="row.o.value === current"
                        :data-active="row.index === active"
                        class="flex cursor-pointer items-center gap-2 px-3 py-1.5 text-sm"
                        :class="[
                            row.index === active ? 'bg-muted' : '',
                            row.o.value === current ? 'font-medium' : '',
                        ]"
                        @click="choose(row.o)"
                        @mousemove="active = row.index"
                    >
                        <span
                            class="min-w-0 flex-1 truncate"
                            :title="row.o.label"
                            >{{ row.o.label }}</span
                        >
                        <span
                            v-if="row.o.value === current"
                            class="shrink-0 text-xs text-muted-foreground"
                            >in use</span
                        >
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
            <p
                v-if="(query || provider) && matches.length"
                class="border-t px-3 py-1 text-xs text-muted-foreground"
            >
                {{ matches.length }} of {{ options.length }}
            </p>
        </div>
    </div>
</template>
