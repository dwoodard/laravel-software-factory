<script setup lang="ts">
import { ChevronRight, Wrench } from '@lucide/vue';
import { computed, ref } from 'vue';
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
    list_worktrees: () => 'Listed the worktrees',
    merge_to_main: (_i, c) =>
        `Asked to merge ${c[0].arguments.member ?? 'a branch'} into main`,
    commit_work: (_i, c) =>
        `Committed "${c[0].arguments.message ?? 'its work'}"`,
    capture_factory: (_i, c) =>
        `Captured ${c[0].arguments.factory ?? 'a factory'} as a blueprint`,
    merge_teammate_branch: () => "Brought in a teammate's branch",
    create_cron_job: (i) => `Scheduled ${count(i, 'job')}`,
    delete_cron_job: (i) => `Removed ${count(i, 'scheduled job')}`,
    list_files: (_i, c) =>
        c.length > 1 ? `Listed files ×${c.length}` : 'Listed files',
    read_file: (i) => `Read ${count(i, 'file')}`,
    search_files: (i) => `Searched for ${count(i, 'term')}`,
    // The CLI's own reads, put on the record as they happened.
    cli_read: (_i, c) =>
        c.length === 1 && c[0].arguments.path
            ? `Read ${c[0].arguments.path}`
            : `Read ${count(c.length, 'file')}`,
    cli_grep: (_i, c) => `Searched ${count(c.length, 'time')}`,
    cli_glob: (_i, c) => `Listed files ×${c.length}`,
    list_models: () => 'Listed models',
    get_settings: () => 'Read its settings',
    update_settings: () => 'Changed its settings',
    set_theme: (_i, c) =>
        `Set the theme${c[0].arguments.theme ? ` to ${c[0].arguments.theme}` : ''}`,
};

/** A call's duration: milliseconds under a second, else seconds. */
const took = (ms: number) =>
    ms < 1000 ? `${ms}ms` : `${(ms / 1000).toFixed(ms < 10000 ? 1 : 0)}s`;

// One row per call, the way it ran. A long turn shows its first calls and a button for the rest.
const FIRST = 6;
const all = ref(false);
const shown = computed(() =>
    all.value ? props.tools : props.tools.slice(0, FIRST),
);
const hidden = computed(() => props.tools.length - shown.value.length);

/** What one call did, in plain words: the server's gist of its result, else a phrase for the tool, else its name. */
const line = (tool: ToolActivity) =>
    tool.gist ||
    SAY[tool.name]?.(itemsIn(tool), [tool]) ||
    args(tool) ||
    tool.name;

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
    <ul class="space-y-1 text-xs" data-testid="tool-activity">
        <li v-for="(tool, i) in shown" :key="i">
            <details class="group rounded-md border">
                <summary
                    class="flex cursor-pointer list-none items-center gap-2 px-2 py-1 select-none [&::-webkit-details-marker]:hidden"
                >
                    <Wrench
                        class="size-3.5 shrink-0"
                        :class="
                            tool.status === 'failed'
                                ? 'text-destructive'
                                : tool.status === 'waiting'
                                  ? 'text-amber-600'
                                  : 'text-muted-foreground'
                        "
                        :aria-label="tool.status"
                    />
                    <span
                        class="min-w-0 flex-1 truncate"
                        :class="{
                            'text-destructive': tool.status === 'failed',
                        }"
                        :title="line(tool)"
                        >{{ line(tool) }}</span
                    >
                    <code
                        class="shrink-0 font-mono text-[11px] text-muted-foreground"
                        >{{ tool.name }}</code
                    >
                    <span
                        v-if="typeof tool.duration_ms === 'number'"
                        class="shrink-0 font-mono text-[11px] text-muted-foreground tabular-nums"
                        >{{ took(tool.duration_ms) }}</span
                    >
                    <ChevronRight
                        class="size-3.5 shrink-0 text-muted-foreground transition-transform group-open:rotate-90"
                    />
                </summary>
                <div
                    class="space-y-1 border-t bg-muted/40 px-2 py-1 font-mono text-[11px]"
                >
                    <p
                        v-if="args(tool)"
                        class="truncate text-muted-foreground"
                        :title="args(tool)"
                    >
                        {{ args(tool) }}
                    </p>
                    <pre class="overflow-x-auto whitespace-pre-wrap">{{
                        JSON.stringify(tool.arguments, null, 2)
                    }}</pre>
                    <pre
                        class="overflow-x-auto whitespace-pre-wrap text-muted-foreground"
                        >{{ tool.summary }}</pre>
                </div>
            </details>
        </li>
        <li v-if="hidden">
            <button
                type="button"
                class="px-2 text-muted-foreground hover:text-foreground"
                @click="all = true"
            >
                {{ hidden }} more {{ hidden === 1 ? 'call' : 'calls'
                }}<span v-if="failed" class="text-destructive">
                    · {{ failed }} failed</span
                >
            </button>
        </li>
    </ul>
</template>
