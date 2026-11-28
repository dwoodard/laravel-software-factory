<script setup lang="ts">
import { Download, ExternalLink, X } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import type { OpenFile } from '@/composables/useOpenFile';

// One file from an agent's worktree, as large as the focus pane: a picture drawn, text with line numbers, and anything
// else offered as a download. The server serves it so that nothing in it runs.
const props = defineProps<{ base: string; file: OpenFile }>();
defineEmits<{ close: [] }>();

const PICTURES = /\.(png|jpe?g|gif|webp|avif|bmp|ico|svg)$/i;
/** Text longer than this many characters is cut, with a note saying so. */
const MAX_TEXT = 500_000;

const url = computed(
    () =>
        `${props.base}/team/${encodeURIComponent(props.file.handle)}/file?path=${encodeURIComponent(props.file.path)}`,
);
const picture = computed(() => PICTURES.test(props.file.path));

const state = ref<
    | { kind: 'loading' }
    | { kind: 'picture' }
    | { kind: 'text'; lines: string[]; cut: boolean }
    | { kind: 'other' }
    | { kind: 'error'; message: string }
>({ kind: 'loading' });

const load = async () => {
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
        const text = await (
            await fetch(asked, { credentials: 'same-origin' })
        ).text();
        if (asked !== url.value) return;
        state.value = {
            kind: 'text',
            lines: text.slice(0, MAX_TEXT).split('\n'),
            cut: text.length > MAX_TEXT,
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
watch(url, load, { immediate: true });

const failedPicture = () =>
    (state.value = { kind: 'error', message: 'Could not draw this picture.' });
</script>

<template>
    <section
        class="flex min-h-0 flex-col"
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
                <a
                    :href="url"
                    target="_blank"
                    rel="noopener"
                    class="rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                    title="Open in a new tab"
                    aria-label="Open in a new tab"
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
                v-else-if="state.kind === 'text'"
                class="w-max min-w-full py-2 font-mono text-xs leading-5"
            >
                <div
                    v-for="(line, i) in state.lines"
                    :key="i"
                    class="flex hover:bg-muted/50"
                >
                    <span
                        class="w-12 shrink-0 pr-3 text-right text-muted-foreground select-none"
                        >{{ i + 1 }}</span
                    >
                    <span class="pr-4 whitespace-pre" v-text="line || ' '" />
                </div>
                <p v-if="state.cut" class="px-4 py-2 text-muted-foreground">
                    The rest of this file is cut. Download it to read all of it.
                </p>
            </div>
            <p
                v-else-if="state.kind === 'other'"
                class="p-4 text-sm text-muted-foreground"
            >
                This file cannot be shown here.
                <a :href="`${url}&download=1`" class="text-primary underline"
                    >Download it</a
                >.
            </p>
            <p v-else class="p-4 text-sm text-destructive">
                {{ state.message }}
            </p>
        </div>
    </section>
</template>
