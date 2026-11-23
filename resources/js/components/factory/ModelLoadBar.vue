<script setup lang="ts">
import { useNow } from '@vueuse/core';
import { computed } from 'vue';
import type { ModelLoadState } from '@/types/factory';

const props = defineProps<{ load: ModelLoadState; offset: number }>();

// Counts in whole seconds from the server's start time, corrected by the server's own clock.
const now = useNow({ interval: 250 });
const elapsed = computed(() =>
    Math.max(
        0,
        Math.floor(
            now.value.getTime() / 1000 + props.offset - props.load.started_at,
        ),
    ),
);

// A real percent when the provider reports one. Otherwise, how long it usually takes, or just the time so far.
const shown = computed(() => {
    if (props.load.percent !== null)
        return {
            width: props.load.percent,
            text: `${props.load.percent}%`,
            steady: true,
        };
    if (props.load.estimate)
        return {
            width: Math.min(
                95,
                Math.round((elapsed.value / props.load.estimate) * 100),
            ),
            text: `${elapsed.value}s · usually about ${props.load.estimate}s`,
            steady: true,
        };

    return { width: 35, text: `${elapsed.value}s`, steady: false };
});
</script>

<template>
    <div class="space-y-1 text-xs" role="status" aria-live="polite">
        <p v-if="load.status === 'failed'" class="text-destructive">
            Could not load {{ load.model
            }}{{ load.message ? `: ${load.message}` : '' }}
        </p>
        <template v-else>
            <div
                class="flex items-center justify-between gap-2 text-muted-foreground"
            >
                <span class="min-w-0 truncate"
                    >{{ load.status === 'loaded' ? 'Loaded' : 'Loading' }}
                    {{ load.model }}…</span
                >
                <span class="shrink-0 tabular-nums">{{
                    load.status === 'loaded' ? 'ready' : shown.text
                }}</span>
            </div>
            <div
                class="h-1.5 overflow-hidden rounded-full bg-muted"
                role="progressbar"
                :aria-valuenow="
                    load.status === 'loaded' ? 100 : (load.percent ?? undefined)
                "
                aria-valuemin="0"
                aria-valuemax="100"
            >
                <div
                    class="h-full rounded-full bg-primary transition-[width] duration-500"
                    :class="{
                        'animate-pulse':
                            load.status === 'loading' && !shown.steady,
                    }"
                    :style="{
                        width: `${load.status === 'loaded' ? 100 : shown.width}%`,
                    }"
                />
            </div>
        </template>
    </div>
</template>
