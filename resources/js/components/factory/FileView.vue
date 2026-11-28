<script setup lang="ts">
import {
    ChevronLeft,
    ChevronRight,
    Download,
    ExternalLink,
    X,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import { openFile } from '@/composables/useOpenFile';
import type { OpenFile } from '@/composables/useOpenFile';
import { highlightLines, languageFor } from '@/lib/markdown';

// One file from an agent's worktree, as large as the focus pane. The Diff tab shows what the branch changed in it, with
// the old and new line numbers. The File tab shows it as it is now: a picture drawn, text with line numbers, anything
// else offered as a download. The server serves it so that nothing in it runs.
const props = defineProps<{
    base: string;
    file: OpenFile;
    /** A project owner may edit a text file and save it into the worktree. */
    canEdit?: boolean;
}>();
defineEmits<{ close: [] }>();

const PICTURES = /\.(png|jpe?g|gif|webp|avif|bmp|ico|svg)$/i;
/** Text longer than this many characters is cut, with a note saying so. */
const MAX_TEXT = 500_000;

const tab = ref<'diff' | 'file'>(props.file.tab ?? 'file');
watch(
    () => [props.file.handle, props.file.path],
    () => (tab.value = props.file.tab ?? 'file'),
);

const query = computed(
    () =>
        `${props.base}/team/${encodeURIComponent(props.file.handle)}/%s?path=${encodeURIComponent(props.file.path)}`,
);
const url = computed(() => query.value.replace('%s', 'file'));
const picture = computed(() => PICTURES.test(props.file.path));
/** The highlight language for this file, by its type. Null shows it as plain text. */
const language = computed(() => languageFor(props.file.path));

// Step through the worktree's changed files without going back to the list.
const files = computed(() => props.file.files ?? []);
const at = computed(() => files.value.indexOf(props.file.path));
const step = (by: number) => {
    const path = files.value[at.value + by];
    if (path) openFile.value = { ...props.file, path, tab: tab.value };
};

// --- the file as it is now -------------------------------------------------------------------------------------------
const state = ref<
    | { kind: 'loading' }
    | { kind: 'picture' }
    | { kind: 'text'; lines: string[]; cut: boolean; raw: string; sha: string }
    | { kind: 'other' }
    | { kind: 'error'; message: string }
>({ kind: 'loading' });

const loadFile = async () => {
    if (picture.value) {
        state.value = { kind: 'picture' };
        return;
    }
    state.value = { kind: 'loading' };
    const asked = url.value;
    try {
        const head = await fetch(asked, {
            method: 'HEAD',
            credentials: 'same-origin',
        });
        if (!head.ok) throw new Error(String(head.status));
        if (!head.headers.get('Content-Type')?.startsWith('text/')) {
            if (asked === url.value) state.value = { kind: 'other' };
            return;
        }
        const res = await fetch(asked, { credentials: 'same-origin' });
        const text = await res.text();
        if (asked !== url.value) return;
        state.value = {
            kind: 'text',
            lines: text.slice(0, MAX_TEXT).split('\n'),
            cut: text.length > MAX_TEXT,
            raw: text,
            sha: res.headers.get('X-Content-Sha1') ?? '',
        };
    } catch (e) {
        if (asked !== url.value) return;
        state.value = {
            kind: 'error',
            message:
                String(e) === 'Error: 404'
                    ? 'This file is not in the worktree. It may have been deleted on this branch.'
                    : 'Could not open this file.',
        };
    }
};
// --- editing: a project owner changes a text file and saves it into the worktree ----------------------------------------
/** The most a save writes, as the server allows. */
const MAX_EDIT_BYTES = 200_000;
const editing = ref<string | null>(null);
const saving = ref(false);
const saveError = ref<string | null>(null);
const editable = computed(
    () =>
        props.canEdit &&
        state.value.kind === 'text' &&
        !state.value.cut &&
        state.value.sha !== '' &&
        new Blob([state.value.raw]).size <= MAX_EDIT_BYTES,
);
const startEdit = () => {
    if (state.value.kind !== 'text') return;
    saveError.value = null;
    editing.value = state.value.raw;
};
const cancelEdit = () => {
    editing.value = null;
    saveError.value = null;
};
const xsrf = () =>
    decodeURIComponent(
        document.cookie
            .split('; ')
            .find((c) => c.startsWith('XSRF-TOKEN='))
            ?.split('=')[1] ?? '',
    );
const save = async () => {
    if (editing.value === null || state.value.kind !== 'text' || saving.value)
        return;
    saving.value = true;
    saveError.value = null;
    try {
        const res = await fetch(
            `${props.base}/team/${encodeURIComponent(props.file.handle)}/file`,
            {
                method: 'PUT',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': xsrf(),
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    path: props.file.path,
                    content: editing.value,
                    was: state.value.sha,
                }),
            },
        );
        const body = await res.json().catch(() => ({}));
        if (!res.ok) {
            saveError.value = body.message ?? 'Could not save the file.';
            return;
        }
        editing.value = null;
        toast.success(`Saved ${props.file.path}.`);
        await loadFile();
    } catch {
        saveError.value = 'Could not save the file.';
    } finally {
        saving.value = false;
    }
};
const onEditorKey = (event: KeyboardEvent) => {
    if ((event.metaKey || event.ctrlKey) && event.key === 's') {
        event.preventDefault();
        save();
    }
    if (event.key === 'Escape') cancelEdit();
};
// Moving to another file or tab leaves the edit, unsaved.
watch([query, tab], () => cancelEdit());

// Each line of the file, highlighted for its type, or null for plain text.
const fileHtml = computed(() =>
    state.value.kind === 'text'
        ? highlightLines(state.value.lines.join('\n'), language.value)
        : null,
);
// Each diff line's code, highlighted on its own after its +, - or space. Header and note rows stay plain.
const diffHtml = computed(() =>
    diff.value.kind === 'rows'
        ? diff.value.rows.map((r) =>
              ['add', 'del', 'same'].includes(r.kind)
                  ? (highlightLines(r.text.slice(1), language.value)?.[0] ??
                    null)
                  : null,
          )
        : [],
);

const failedPicture = () =>
    (state.value = { kind: 'error', message: 'Could not draw this picture.' });

// --- what the branch changed in it -----------------------------------------------------------------------------------
type DiffRow = {
    kind: 'add' | 'del' | 'same' | 'hunk' | 'note';
    old: number | null;
    new: number | null;
    text: string;
};
const diff = ref<
    | { kind: 'loading' }
    | { kind: 'rows'; rows: DiffRow[]; cut: boolean }
    | { kind: 'error'; message: string }
>({ kind: 'loading' });

/** A unified diff as rows with their old and new line numbers. The file header lines are left out. */
const rowsOf = (text: string): DiffRow[] => {
    const rows: DiffRow[] = [];
    let oldLine = 0;
    let newLine = 0;
    let inHunk = false;
    for (const line of text.split('\n')) {
        const hunk = /^@@ -(\d+)(?:,\d+)? \+(\d+)(?:,\d+)? @@/.exec(line);
        if (hunk) {
            oldLine = Number(hunk[1]);
            newLine = Number(hunk[2]);
            inHunk = true;
            rows.push({ kind: 'hunk', old: null, new: null, text: line });
        } else if (!inHunk) {
            if (line.startsWith('Binary files'))
                rows.push({
                    kind: 'note',
                    old: null,
                    new: null,
                    text: 'This is a binary file, so there is no line diff. Open the File tab to see it.',
                });
        } else if (line.startsWith('+')) {
            rows.push({ kind: 'add', old: null, new: newLine++, text: line });
        } else if (line.startsWith('-')) {
            rows.push({ kind: 'del', old: oldLine++, new: null, text: line });
        } else if (line.startsWith('\\')) {
            rows.push({ kind: 'note', old: null, new: null, text: line });
        } else if (line !== '' || rows.length) {
            rows.push({
                kind: 'same',
                old: oldLine++,
                new: newLine++,
                text: line,
            });
        }
    }
    while (
        rows.length &&
        rows[rows.length - 1].kind === 'same' &&
        rows[rows.length - 1].text === ''
    )
        rows.pop();

    return rows;
};

const loadDiff = async () => {
    diff.value = { kind: 'loading' };
    const asked = query.value.replace('%s', 'diff');
    try {
        const res = await fetch(asked, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        const body = await res.json();
        if (asked !== query.value.replace('%s', 'diff')) return;
        diff.value = res.ok
            ? {
                  kind: 'rows',
                  rows: rowsOf(String(body.diff ?? '')),
                  cut: !!body.truncated,
              }
            : {
                  kind: 'error',
                  message: body.message ?? 'Could not load the diff.',
              };
    } catch {
        if (asked === query.value.replace('%s', 'diff'))
            diff.value = { kind: 'error', message: 'Could not load the diff.' };
    }
};

watch([query, tab], () => (tab.value === 'diff' ? loadDiff() : loadFile()), {
    immediate: true,
});

const rowClass = (kind: DiffRow['kind']) =>
    ({
        add: 'bg-emerald-500/10 text-emerald-800 dark:text-emerald-200',
        del: 'bg-red-500/10 text-red-800 dark:text-red-200',
        hunk: 'bg-sky-500/5 text-sky-700 dark:text-sky-300',
        note: 'text-muted-foreground italic',
        same: '',
    })[kind];
</script>

<template>
    <section
        class="code flex min-h-0 flex-col"
        aria-label="File"
        data-testid="file-view"
    >
        <header
            class="flex items-center justify-between gap-3 border-b px-4 py-2 text-sm"
        >
            <span class="flex min-w-0 items-center gap-2">
                <code class="truncate font-medium" :title="file.path">{{
                    file.path
                }}</code>
                <span class="shrink-0 text-xs text-muted-foreground"
                    >in {{ file.agent }}'s worktree</span
                >
            </span>
            <span class="flex shrink-0 items-center gap-1">
                <span
                    class="mr-1 flex rounded-md border p-0.5 text-xs"
                    role="tablist"
                >
                    <button
                        v-for="t in ['diff', 'file'] as const"
                        :key="t"
                        type="button"
                        role="tab"
                        class="rounded px-2 py-0.5 capitalize"
                        :class="
                            tab === t
                                ? 'bg-muted font-medium text-foreground'
                                : 'text-muted-foreground hover:text-foreground'
                        "
                        :aria-selected="tab === t"
                        :data-testid="`file-view-tab-${t}`"
                        @click="tab = t"
                    >
                        {{ t }}
                    </button>
                </span>
                <template v-if="files.length > 1 && at >= 0">
                    <button
                        type="button"
                        class="rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground disabled:opacity-40"
                        :disabled="at === 0"
                        title="Previous changed file"
                        aria-label="Previous changed file"
                        @click="step(-1)"
                    >
                        <ChevronLeft class="size-4" />
                    </button>
                    <span class="text-xs text-muted-foreground tabular-nums"
                        >{{ at + 1 }} of {{ files.length }}</span
                    >
                    <button
                        type="button"
                        class="rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground disabled:opacity-40"
                        :disabled="at === files.length - 1"
                        title="Next changed file"
                        aria-label="Next changed file"
                        @click="step(1)"
                    >
                        <ChevronRight class="size-4" />
                    </button>
                </template>
                <a
                    :href="url"
                    target="_blank"
                    rel="noopener"
                    class="rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                    title="Open the file in a new tab"
                    aria-label="Open the file in a new tab"
                    ><ExternalLink class="size-4"
                /></a>
                <a
                    :href="`${url}&download=1`"
                    class="rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                    title="Download"
                    aria-label="Download"
                    ><Download class="size-4"
                /></a>
                <button
                    type="button"
                    class="rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                    title="Close"
                    aria-label="Close the file"
                    data-testid="file-view-close"
                    @click="$emit('close')"
                >
                    <X class="size-4" />
                </button>
            </span>
        </header>

        <div class="min-h-0 flex-1 overflow-auto">
            <template v-if="tab === 'diff'">
                <p
                    v-if="diff.kind === 'loading'"
                    class="p-4 text-sm text-muted-foreground"
                >
                    Loading…
                </p>
                <p
                    v-else-if="diff.kind === 'error'"
                    class="p-4 text-sm text-destructive"
                >
                    {{ diff.message }}
                </p>
                <div
                    v-else
                    class="w-max min-w-full py-2 font-mono text-xs leading-5"
                    data-testid="file-view-diff"
                >
                    <div
                        v-for="(r, i) in diff.rows"
                        :key="i"
                        class="flex"
                        :class="rowClass(r.kind)"
                    >
                        <span
                            class="w-12 shrink-0 pr-2 text-right text-muted-foreground/70 select-none"
                            >{{ r.old ?? '' }}</span
                        >
                        <span
                            class="w-12 shrink-0 pr-3 text-right text-muted-foreground/70 select-none"
                            >{{ r.new ?? '' }}</span
                        >
                        <span
                            v-if="diffHtml[i] != null"
                            class="pr-4 whitespace-pre"
                            ><span class="select-none">{{ r.text[0] }}</span
                            ><span v-html="diffHtml[i] || ' '"
                        /></span>
                        <span
                            v-else
                            class="pr-4 whitespace-pre"
                            v-text="r.text || ' '"
                        />
                    </div>
                    <p
                        v-if="!diff.rows.length"
                        class="px-4 text-muted-foreground"
                    >
                        No changes.
                    </p>
                    <p v-if="diff.cut" class="px-4 py-2 text-muted-foreground">
                        The rest of this diff is cut. Open the File tab to read
                        the whole file.
                    </p>
                </div>
            </template>

            <template v-else>
                <p
                    v-if="state.kind === 'loading'"
                    class="p-4 text-sm text-muted-foreground"
                >
                    Loading…
                </p>
                <div
                    v-else-if="state.kind === 'picture'"
                    class="flex min-h-full items-center justify-center p-6"
                    style="
                        background-image: conic-gradient(
                            rgb(127 127 127 / 0.15) 25%,
                            transparent 0 50%,
                            rgb(127 127 127 / 0.15) 0 75%,
                            transparent 0
                        );
                        background-size: 16px 16px;
                    "
                >
                    <img
                        :src="url"
                        :alt="file.path"
                        class="max-h-[calc(100vh-10rem)] max-w-full object-contain"
                        :class="{ 'min-w-64': /\.svg$/i.test(file.path) }"
                        @error="failedPicture"
                    />
                </div>
                <div
                    v-else-if="state.kind === 'text' && editing !== null"
                    class="flex h-full flex-col"
                >
                    <div
                        class="flex items-center justify-between gap-2 border-b px-4 py-1.5 text-xs"
                    >
                        <span
                            v-if="saveError"
                            class="text-destructive"
                            data-testid="file-view-save-error"
                            >{{ saveError }}</span
                        >
                        <span v-else class="text-muted-foreground"
                            >Editing. Saving writes it into the worktree,
                            uncommitted. ⌘S saves, Esc cancels.</span
                        >
                        <span class="flex shrink-0 gap-1">
                            <button
                                type="button"
                                class="rounded border px-2 py-0.5 hover:bg-muted"
                                @click="cancelEdit"
                            >
                                Cancel
                            </button>
                            <button
                                type="button"
                                class="rounded bg-primary px-2 py-0.5 text-primary-foreground disabled:opacity-60"
                                :disabled="saving || editing === state.raw"
                                data-testid="file-view-save"
                                @click="save"
                            >
                                {{ saving ? 'Saving…' : 'Save' }}
                            </button>
                        </span>
                    </div>
                    <textarea
                        v-model="editing"
                        class="min-h-0 flex-1 resize-none bg-background p-4 font-mono text-xs leading-5 outline-none"
                        spellcheck="false"
                        wrap="off"
                        :aria-label="`Edit ${file.path}`"
                        data-testid="file-view-editor"
                        @keydown="onEditorKey"
                    />
                </div>
                <div
                    v-else-if="state.kind === 'text'"
                    class="relative w-max min-w-full py-2 font-mono text-xs leading-5"
                >
                    <button
                        v-if="editable"
                        type="button"
                        class="sticky top-2 left-full z-10 float-right mr-4 rounded border bg-background px-2 py-0.5 font-sans text-xs hover:bg-muted"
                        data-testid="file-view-edit"
                        @click="startEdit"
                    >
                        Edit
                    </button>
                    <div
                        v-for="(line, i) in state.lines"
                        :key="i"
                        class="flex hover:bg-muted/50"
                    >
                        <span
                            class="w-12 shrink-0 pr-3 text-right text-muted-foreground select-none"
                            >{{ i + 1 }}</span
                        >
                        <span
                            v-if="fileHtml"
                            class="pr-4 whitespace-pre"
                            v-html="fileHtml[i] || ' '"
                        />
                        <span
                            v-else
                            class="pr-4 whitespace-pre"
                            v-text="line || ' '"
                        />
                    </div>
                    <p v-if="state.cut" class="px-4 py-2 text-muted-foreground">
                        The rest of this file is cut. Download it to read all of
                        it.
                    </p>
                </div>
                <p
                    v-else-if="state.kind === 'other'"
                    class="p-4 text-sm text-muted-foreground"
                >
                    This file cannot be shown here.
                    <a
                        :href="`${url}&download=1`"
                        class="text-primary underline"
                        >Download it</a
                    >.
                </p>
                <p v-else class="p-4 text-sm text-destructive">
                    {{ state.message }}
                </p>
            </template>
        </div>
    </section>
</template>

<style scoped>
/* Code colours by token, the same as code in chat. */
.code :deep(.hljs-keyword),
.code :deep(.hljs-selector-tag),
.code :deep(.hljs-literal),
.code :deep(.hljs-meta) {
    color: #c2410c;
}
.code :deep(.hljs-string),
.code :deep(.hljs-regexp) {
    color: #15803d;
}
.code :deep(.hljs-number),
.code :deep(.hljs-attr),
.code :deep(.hljs-attribute),
.code :deep(.hljs-variable),
.code :deep(.hljs-template-variable) {
    color: #1d4ed8;
}
.code :deep(.hljs-title),
.code :deep(.hljs-function),
.code :deep(.hljs-name),
.code :deep(.hljs-section) {
    color: #7e22ce;
}
.code :deep(.hljs-comment),
.code :deep(.hljs-quote) {
    color: var(--muted-foreground);
    font-style: italic;
}
:global(.dark) .code :deep(.hljs-keyword),
:global(.dark) .code :deep(.hljs-selector-tag),
:global(.dark) .code :deep(.hljs-literal),
:global(.dark) .code :deep(.hljs-meta) {
    color: #fb923c;
}
:global(.dark) .code :deep(.hljs-string),
:global(.dark) .code :deep(.hljs-regexp) {
    color: #4ade80;
}
:global(.dark) .code :deep(.hljs-number),
:global(.dark) .code :deep(.hljs-attr),
:global(.dark) .code :deep(.hljs-attribute),
:global(.dark) .code :deep(.hljs-variable),
:global(.dark) .code :deep(.hljs-template-variable) {
    color: #7dd3fc;
}
:global(.dark) .code :deep(.hljs-title),
:global(.dark) .code :deep(.hljs-function),
:global(.dark) .code :deep(.hljs-name),
:global(.dark) .code :deep(.hljs-section) {
    color: #d8b4fe;
}
</style>
