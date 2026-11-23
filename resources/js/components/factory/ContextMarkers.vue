<script setup lang="ts">
import { computed, ref } from 'vue';

// The context window as a bar with two markers a person can drag: where a summary starts in the background, and where
// the next request waits for one. Values are percent of the window.
const compact = defineModel<number>('compact', { required: true });
const force = defineModel<number>('force', { required: true });
const props = defineProps<{
    window: number;
    used?: number | null;
    disabled?: boolean;
}>();
const emit = defineEmits<{ commit: [] }>();

const track = ref<HTMLElement>();
const dragging = ref<'compact' | 'force' | null>(null);

const LIMITS = { compact: [10, 95], force: [20, 99] } as const;
const set = (which: 'compact' | 'force', value: number) => {
    const [min, max] = LIMITS[which];
    const next = Math.round(Math.min(max, Math.max(min, value)));
    // The markers never cross: the second threshold stays above the first.
    if (which === 'compact') compact.value = Math.min(next, force.value - 1);
    else force.value = Math.max(next, compact.value + 1);
};

const at = (e: PointerEvent) => {
    const box = track.value?.getBoundingClientRect();
    return box ? ((e.clientX - box.left) / box.width) * 100 : 0;
};
const down = (which: 'compact' | 'force', e: PointerEvent) => {
    if (props.disabled) return;
    dragging.value = which;
    (e.target as HTMLElement).setPointerCapture(e.pointerId);
};
const move = (e: PointerEvent) => dragging.value && set(dragging.value, at(e));
const up = () => {
    if (!dragging.value) return;
    dragging.value = null;
    emit('commit');
};
const key = (which: 'compact' | 'force', e: KeyboardEvent) => {
    if (props.disabled || !['ArrowLeft', 'ArrowRight'].includes(e.key)) return;
    e.preventDefault();
    // Stop here, so the arrows move the marker and not the popup's agent.
    e.stopPropagation();
    set(
        which,
        (which === 'compact' ? compact.value : force.value) +
            (e.key === 'ArrowLeft' ? -1 : 1) * (e.shiftKey ? 5 : 1),
    );
    emit('commit');
};

const short = (tokens: number) =>
    tokens >= 1_000_000
        ? `${+(tokens / 1_000_000).toFixed(1)}M`
        : tokens >= 1000
          ? `${+(tokens / 1000).toFixed(tokens >= 10_000 ? 0 : 1)}k`
          : String(tokens);
const tokensAt = (pct: number) => short(Math.round((props.window * pct) / 100));
const usedPct = computed(() =>
    props.used == null
        ? 0
        : Math.min(100, (props.used / Math.max(1, props.window)) * 100),
);
</script>

<template>
    <div>
        <div class="relative mb-1 h-4 text-[11px] text-muted-foreground">
            <span
                class="absolute -translate-x-1/2 font-mono text-primary"
                :style="{ left: `${compact}%` }"
                >{{ tokensAt(compact) }}</span
            >
            <span
                class="absolute -translate-x-1/2 font-mono text-foreground"
                :style="{ left: `${force}%` }"
                >{{ tokensAt(force) }}</span
            >
        </div>
        <div class="flex items-center gap-3">
            <div
                ref="track"
                class="relative h-3 min-w-0 flex-1 rounded-full bg-muted"
                @pointermove="move"
                @pointerup="up"
                @pointercancel="up"
            >
                <div
                    class="h-full rounded-full bg-primary/60"
                    :style="{ width: `${usedPct}%` }"
                />
                <div
                    class="absolute inset-y-0 rounded-r-full bg-[repeating-linear-gradient(135deg,transparent,transparent_3px,rgb(127_127_127/0.25)_3px,rgb(127_127_127/0.25)_6px)]"
                    :style="{ left: `${force}%`, right: 0 }"
                />
                <button
                    type="button"
                    role="slider"
                    aria-label="Start a summary in the background at this percent of the window"
                    :aria-valuenow="compact"
                    aria-valuemin="10"
                    aria-valuemax="95"
                    :disabled="disabled"
                    class="absolute -top-1.5 h-6 w-1.5 -translate-x-1/2 cursor-ew-resize rounded-sm bg-primary outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed"
                    :style="{ left: `${compact}%` }"
                    data-testid="marker-compact"
                    @pointerdown="down('compact', $event)"
                    @keydown="key('compact', $event)"
                />
                <button
                    type="button"
                    role="slider"
                    aria-label="Make the next request wait for a summary at this percent of the window"
                    :aria-valuenow="force"
                    aria-valuemin="20"
                    aria-valuemax="99"
                    :disabled="disabled"
                    class="absolute -top-1.5 h-6 w-1.5 -translate-x-1/2 cursor-ew-resize rounded-sm bg-foreground outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed"
                    :style="{ left: `${force}%` }"
                    data-testid="marker-force"
                    @pointerdown="down('force', $event)"
                    @keydown="key('force', $event)"
                />
            </div>
            <span class="shrink-0 font-mono text-xs text-muted-foreground"
                >{{ used == null ? '–' : short(used) }} / {{ short(window) }} ·
                {{ Math.round(usedPct) }}%</span
            >
        </div>
    </div>
</template>
