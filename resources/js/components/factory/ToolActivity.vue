<script setup lang="ts">
import { computed } from 'vue';
import type { ToolActivity } from '@/types/factory';

const props = defineProps<{ tools: ToolActivity[] }>();
const failed = computed(() => props.tools.filter((t) => t.status === 'failed').length);

// The one argument that says what the call was about, for the collapsed row.
const subject = (tool: ToolActivity) => {
    const value = ['path', 'pattern', 'title', 'theme', 'name', 'id'].map((k) => tool.arguments[k]).find((v) => v !== undefined && v !== null && v !== '');

    return value === undefined ? '' : String(value);
};
</script>

<template>
    <details class="rounded-md border text-xs">
        <summary class="cursor-pointer select-none px-2 py-1 text-muted-foreground">
            Used {{ tools.length }} tool{{ tools.length === 1 ? '' : 's' }}<template v-if="failed"> · {{ failed }} failed</template>
        </summary>
        <ul class="divide-y border-t">
            <li v-for="(tool, i) in tools" :key="i">
                <details>
                    <summary class="flex cursor-pointer items-center gap-2 px-2 py-1">
                        <span :class="tool.status === 'failed' ? 'text-destructive' : 'text-emerald-600 dark:text-emerald-400'" :aria-label="tool.status">{{ tool.status === 'failed' ? '✗' : '✓' }}</span>
                        <code class="font-mono">{{ tool.name }}</code>
                        <span class="truncate font-mono text-muted-foreground">{{ subject(tool) }}</span>
                    </summary>
                    <div class="space-y-1 border-t bg-muted/40 px-2 py-1 font-mono text-[11px]">
                        <pre class="overflow-x-auto whitespace-pre-wrap">{{ JSON.stringify(tool.arguments, null, 2) }}</pre>
                        <pre class="overflow-x-auto whitespace-pre-wrap text-muted-foreground">{{ tool.summary }}</pre>
                    </div>
                </details>
            </li>
        </ul>
    </details>
</template>
