<script setup lang="ts">
import { useResizeObserver } from '@vueuse/core';
import { computed, ref } from 'vue';

// Shows at most `lines` lines of whatever is inside, with a button to show the rest. Zero means no limit.
const props = defineProps<{ lines: number }>();

const body = ref<HTMLElement>();
const open = ref(false);
const overflows = ref(false);

// One line of this text is 1.5 times its font size, so the limit is a height the browser can cut at.
const limit = computed(() => `${props.lines * 1.5}em`);
useResizeObserver(body, () => {
    const el = body.value;
    if (!el || !props.lines || open.value) return;
    overflows.value = el.scrollHeight > el.clientHeight + 2;
});
</script>

<template>
    <div>
        <div
            ref="body"
            :class="{ 'overflow-hidden': lines && !open }"
            :style="lines && !open ? { maxHeight: limit } : undefined"
            data-testid="clamped"
        >
            <slot />
        </div>
        <button
            v-if="lines && (overflows || open)"
            type="button"
            class="mt-1 text-xs text-muted-foreground underline hover:text-foreground"
            @click="open = !open"
        >
            {{ open ? 'Show less' : 'Show all' }}
        </button>
    </div>
</template>
