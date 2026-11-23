<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { search } from '@/lib/palette';
import type { Command } from '@/lib/palette';

const open = defineModel<boolean>('open', { required: true });
const props = defineProps<{ commands: Command[] }>();

const query = ref('');
const index = ref(0);
const input = ref<HTMLInputElement>();

const results = computed(() =>
    search(props.commands, query.value).slice(0, 50),
);

watch(open, async (isOpen) => {
    if (!isOpen) return;
    query.value = '';
    index.value = 0;
    await nextTick();
    input.value?.focus();
});
watch(query, () => (index.value = 0));

function run(command: Command | undefined) {
    if (!command) return;
    open.value = false;
    command.run();
}

function key(event: KeyboardEvent) {
    if (event.key === 'ArrowDown')
        index.value = Math.min(index.value + 1, results.value.length - 1);
    else if (event.key === 'ArrowUp')
        index.value = Math.max(index.value - 1, 0);
    else if (event.key === 'Enter') run(results.value[index.value]);
    else if (event.key === 'Escape') open.value = false;
    else return;
    event.preventDefault();
    nextTick(() =>
        document
            .querySelector('[data-palette-active="true"]')
            ?.scrollIntoView({ block: 'nearest' }),
    );
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="top-[20%] w-[min(40rem,95vw)] translate-y-0 gap-0 overflow-hidden p-0 sm:max-w-none"
            :show-close-button="false"
        >
            <DialogTitle class="sr-only">Command palette</DialogTitle>
            <input
                ref="input"
                v-model="query"
                class="w-full border-b bg-transparent px-4 py-3 text-sm outline-none"
                placeholder="Type a command, page, work item or conversation"
                aria-label="Command"
                @keydown="key"
            />
            <ul class="max-h-80 overflow-y-auto py-1" role="listbox">
                <li
                    v-if="!results.length"
                    class="px-4 py-3 text-sm text-muted-foreground"
                >
                    No matches.
                </li>
                <li
                    v-for="(c, i) in results"
                    :key="c.id"
                    role="option"
                    :aria-selected="i === index"
                    :data-palette-active="i === index"
                    class="flex cursor-pointer items-center justify-between gap-3 px-4 py-2 text-sm"
                    :class="{ 'bg-muted': i === index }"
                    @mousemove="index = i"
                    @click="run(c)"
                >
                    <span
                        ><span class="mr-2 text-xs text-muted-foreground">{{
                            c.group
                        }}</span
                        >{{ c.label }}</span
                    >
                    <span
                        v-if="c.hint"
                        class="font-mono text-xs text-muted-foreground"
                        >{{ c.hint }}</span
                    >
                </li>
            </ul>
        </DialogContent>
    </Dialog>
</template>
