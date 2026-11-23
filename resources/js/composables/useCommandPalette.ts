import { computed, reactive, ref } from 'vue';
import { onBeforeUnmount } from 'vue';
import type { Command } from '@/lib/palette';

// One palette for the whole app. The layout shows it and answers Cmd+K. Pages add their own commands
// while they are on screen, and they disappear when the page is left.
const open = ref(false);
const registry = reactive(new Map<symbol, () => Command[]>());

export function useCommandPalette() {
    return {
        open,
        toggle: () => (open.value = !open.value),
        show: () => (open.value = true),
        pageCommands: computed(() =>
            [...registry.values()].flatMap((getter) => getter()),
        ),
    };
}

export function registerCommands(getter: () => Command[]): void {
    const key = Symbol('commands');
    registry.set(key, getter);
    onBeforeUnmount(() => registry.delete(key));
}
