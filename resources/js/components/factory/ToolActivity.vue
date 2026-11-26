<script setup lang="ts">
import { ChevronDown } from '@lucide/vue';
import { computed } from 'vue';
import type { ToolActivity } from '@/types/factory';

const props = defineProps<{ tools: ToolActivity[] }>();

const failed = computed(
    () => props.tools.filter((t) => t.status === 'failed').length,
);

const LISTS = ['ids', 'items', 'pages', 'jobs', 'files', 'paths', 'patterns'];
/** How many things one call acted on: the length of its list, or one. */
const itemsIn = (tool: ToolActivity) => {
    for (const key of LISTS) {
        const value = tool.arguments[key];
        if (Array.isArray(value)) return value.length;
    }

    return 1;
};
const count = (n: number, one: string, many = `${one}s`) =>
    `${n} ${n === 1 ? one : many}`;

type Say = (items: number, calls: ToolActivity[]) => string;
// What each tool did, in plain words. Anything not listed shows its own name.
const SAY: Record<string, Say> = {
    list_pages: (_i, c) =>
        c.length > 1 ? `Listed pages ×${c.length}` : 'Listed pages',
    read_page: (i) => `Read ${count(i, 'page')}`,
    write_page: (i) => `Wrote ${count(i, 'page')}`,
    delete_page: (i) => `Deleted ${count(i, 'item')}`,
    move_page: (i) => `Moved ${count(i, 'item')}`,
    create_folder: (i, c) =>
        i === 1 && c[0].arguments.title
            ? `Created folder "${c[0].arguments.title}"`
            : `Created ${count(i, 'folder')}`,
    list_work_items: () => 'Listed work items',
    create_work_item: (i, c) =>
        i === 1 && c[0].arguments.title
            ? `Created work item "${c[0].arguments.title}"`
            : `Created ${count(i, 'work item')}`,
    draft_spec: (_i, c) =>
        `Drafted the spec of work item ${c[0].arguments.work_item_id ?? ''}`.trim(),
    get_work_item: (_i, c) =>
        c.length > 1 ? `Read work items ×${c.length}` : 'Read a work item',
    judge_criterion: (_i, c) =>
        `Judged ${count(c.length, 'criterion', 'criteria')}`,
    show_diff: () => 'Looked at the diff',
    list_cron_jobs: () => 'Listed scheduled jobs',
    create_cron_job: (i) => `Scheduled ${count(i, 'job')}`,
    delete_cron_job: (i) => `Removed ${count(i, 'scheduled job')}`,
    list_files: (_i, c) =>
        c.length > 1 ? `Listed files ×${c.length}` : 'Listed files',
    read_file: (i) => `Read ${count(i, 'file')}`,
    search_files: (i) => `Searched for ${count(i, 'term')}`,
    list_models: () => 'Listed models',
    get_settings: () => 'Read its settings',
    update_settings: () => 'Changed its settings',
    set_theme: (_i, c) =>
        `Set the theme${c[0].arguments.theme ? ` to ${c[0].arguments.theme}` : ''}`,
};

// One phrase per tool, in the order the agent first used it, counting only what worked.
const summary = computed(() => {
    const done = props.tools.filter((t) => t.status === 'completed');
    const names = [...new Set(done.map((t) => t.name))];
    const parts = names.map((name) => {
        const calls = done.filter((t) => t.name === name);
        const items = calls.reduce((sum, t) => sum + itemsIn(t), 0);

        return (
            SAY[name]?.(items, calls) ??
            `${name}${calls.length > 1 ? ` ×${calls.length}` : ''}`
        );
    });

    return parts.join(' · ') || 'Tried to use tools';
});

const SHORT = 36;
const clip = (text: string, max = SHORT) =>
    text.length > max ? `${text.slice(0, max - 1)}…` : text;
const name = (x: unknown) =>
    typeof x === 'object' && x
        ? String(
              (x as Record<string, unknown>).title ??
                  (x as Record<string, unknown>).name ??
                  (x as Record<string, unknown>).path ??
                  (x as Record<string, unknown>).id ??
                  '',
          )
        : String(x);

/** One argument as "key=value". Long text shows its length, and lists show their first few entries. */
const field = (key: string, value: unknown): string => {
    if (Array.isArray(value)) {
        const names = value.map(name);

        return `${key}=${names.slice(0, 4).join(', ')}${names.length > 4 ? `, +${names.length - 4} more` : ''}`;
    }
    if (typeof value === 'string')
        return value.length > 60
            ? `${key}=${value.length} chars`
            : `${key}=${clip(value, 40)}`;
    if (value === null || value === undefined || value === '') return '';

    return `${key}=${String(value)}`;
};
// All of a call's arguments on one line: it is what the agent asked for.
const args = (tool: ToolActivity) =>
    Object.entries(tool.arguments)
        .map(([k, v]) => field(k, v))
        .filter(Boolean)
        .join('  ');
</script>

<template>
    <details class="group rounded-md border text-xs">
        <summary
            class="flex cursor-pointer list-none items-center justify-between gap-2 px-2.5 py-1.5 select-none [&::-webkit-details-marker]:hidden"
        >
            <span class="min-w-0 truncate" :title="summary">
                {{ summary
                }}<span v-if="failed" class="text-destructive">
                    · {{ failed }} failed</span
                >
            </span>
            <span
                class="flex shrink-0 items-center gap-1 text-muted-foreground"
            >
                {{ tools.length }} call{{ tools.length === 1 ? '' : 's' }}
                <ChevronDown
                    class="size-3.5 transition-transform group-open:rotate-180"
                />
            </span>
        </summary>
        <ul class="divide-y border-t">
            <li v-for="(tool, i) in tools" :key="i">
                <details>
                    <summary class="cursor-pointer px-2.5 py-1">
                        <span class="flex items-center gap-2">
                            <span
                                :class="
                                    tool.status === 'failed'
                                        ? 'text-destructive'
                                        : 'text-emerald-600 dark:text-emerald-400'
                                "
                                :aria-label="tool.status"
                                >{{
                                    tool.status === 'failed' ? '✗' : '✓'
                                }}</span
                            >
                            <code class="shrink-0 font-mono">{{
                                tool.name
                            }}</code>
                            <span
                                class="truncate font-mono text-muted-foreground"
                                :title="args(tool)"
                                >{{ args(tool) }}</span
                            >
                        </span>
                        <span
                            v-if="tool.gist"
                            class="mt-0.5 block truncate pl-5 text-[11px]"
                            :class="
                                tool.status === 'failed'
                                    ? 'text-destructive'
                                    : 'text-muted-foreground'
                            "
                            :title="tool.gist"
                            >→ {{ tool.gist }}</span
                        >
                    </summary>
                    <div
                        class="space-y-1 border-t bg-muted/40 px-2.5 py-1 font-mono text-[11px]"
                    >
                        <pre class="overflow-x-auto whitespace-pre-wrap">{{
                            JSON.stringify(tool.arguments, null, 2)
                        }}</pre>
                        <pre
                            class="overflow-x-auto whitespace-pre-wrap text-muted-foreground"
                            >{{ tool.summary }}</pre>
                    </div>
                </details>
            </li>
        </ul>
    </details>
</template>
