<script setup lang="ts">
import { computed } from 'vue';
import type { ContextInfo } from '@/types/factory';

const props = defineProps<{ context: ContextInfo }>();

const level = computed(() =>
    props.context.pct >= props.context.force_at_pct
        ? 'bg-destructive'
        : props.context.pct >= props.context.compact_at_pct
          ? 'bg-amber-500'
          : 'bg-primary',
);
</script>

<template>
    <div
        class="px-4 py-2"
        :title="`About ${context.tokens} of ${context.window} tokens (estimated from message length)`"
    >
        <div class="relative h-2 overflow-hidden rounded-full bg-muted">
            <div
                class="h-full transition-all"
                :class="level"
                :style="{ width: `${context.pct}%` }"
            />
            <div
                class="absolute inset-y-0 w-px bg-foreground/50"
                :style="{ left: `${context.compact_at_pct}%` }"
            />
            <div
                class="absolute inset-y-0 w-px bg-foreground"
                :style="{ left: `${context.force_at_pct}%` }"
            />
        </div>
        <div
            class="mt-1 flex justify-between text-[11px] text-muted-foreground"
        >
            <span>Context about {{ context.pct }}% (estimate)</span>
            <span>{{
                !context.compaction
                    ? 'compaction off'
                    : context.compacted
                      ? 'older messages summarized'
                      : 'compaction on'
            }}</span>
        </div>
    </div>
</template>
