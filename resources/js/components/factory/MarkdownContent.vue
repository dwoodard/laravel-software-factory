<script setup lang="ts">
import { computed } from 'vue';
import { renderMarkdown } from '@/lib/markdown';

const props = defineProps<{ source: string }>();
const html = computed(() => renderMarkdown(props.source));

// The Copy button on a code block copies that block's text.
const onClick = (event: MouseEvent) => {
    const button = (event.target as HTMLElement).closest(
        'button[data-copy]',
    ) as HTMLButtonElement | null;
    const code = button?.closest('.md-code')?.querySelector('code');
    if (!button || !code) return;

    navigator.clipboard?.writeText(code.textContent ?? '');
    button.textContent = 'Copied';
    setTimeout(() => (button.textContent = 'Copy'), 1500);
};
</script>

<template>
    <!-- The HTML is produced by markdown-it with raw HTML off and then sanitized by DOMPurify. -->
    <div class="md" @click="onClick" v-html="html" />
</template>

<style scoped>
.md {
    overflow-wrap: anywhere;
    line-height: 1.55;
}
.md :deep(> :first-child) {
    margin-top: 0;
}
.md :deep(> :last-child) {
    margin-bottom: 0;
}
.md :deep(p),
.md :deep(ul),
.md :deep(ol),
.md :deep(blockquote) {
    margin: 0.5em 0;
}
.md :deep(ul) {
    list-style: disc;
    padding-left: 1.25rem;
}
.md :deep(ol) {
    list-style: decimal;
    padding-left: 1.25rem;
}
.md :deep(h1),
.md :deep(h2),
.md :deep(h3),
.md :deep(h4) {
    margin: 0.9em 0 0.35em;
    font-weight: 600;
    line-height: 1.3;
}
.md :deep(h1) {
    font-size: 1.15em;
}
.md :deep(h2) {
    font-size: 1.08em;
}
.md :deep(a) {
    text-decoration: underline;
}
.md :deep(blockquote) {
    border-left: 2px solid var(--border);
    padding-left: 0.75rem;
    color: var(--muted-foreground);
}
.md :deep(hr) {
    margin: 0.8em 0;
    border-color: var(--border);
}
.md :deep(:not(pre) > code) {
    border-radius: 4px;
    background: var(--background);
    padding: 0.1em 0.35em;
    font-size: 0.9em;
}
.md :deep(.md-table) {
    margin: 0.6em 0;
    overflow-x: auto;
}
.md :deep(table) {
    border-collapse: collapse;
    font-size: 0.92em;
}
.md :deep(th),
.md :deep(td) {
    border: 1px solid var(--border);
    padding: 0.25rem 0.5rem;
    text-align: left;
    vertical-align: top;
}
/* A heading is never split inside a word, so a narrow column such as "Step" stays as wide as its heading. */
.md :deep(th) {
    background: var(--background);
    font-weight: 600;
    overflow-wrap: normal;
    word-break: normal;
}
.md :deep(.md-code) {
    margin: 0.6em 0;
    overflow: hidden;
    border: 1px solid var(--border);
    border-radius: 6px;
    background: var(--background);
}
.md :deep(.md-code-bar) {
    display: flex;
    justify-content: space-between;
    align-items: center;
    border-bottom: 1px solid var(--border);
    padding: 0.15rem 0.5rem;
    font-size: 0.75em;
    color: var(--muted-foreground);
}
.md :deep(.md-code-bar button) {
    border-radius: 4px;
    padding: 0 0.35rem;
}
.md :deep(.md-code-bar button:hover) {
    color: var(--foreground);
}
.md :deep(pre) {
    margin: 0;
    overflow-x: auto;
    padding: 0.55rem 0.7rem;
    font-size: 0.85em;
    line-height: 1.5;
}
.md :deep(.hljs-keyword),
.md :deep(.hljs-selector-tag),
.md :deep(.hljs-literal) {
    color: #c2410c;
}
.md :deep(.hljs-string),
.md :deep(.hljs-regexp),
.md :deep(.hljs-addition) {
    color: #15803d;
}
.md :deep(.hljs-number),
.md :deep(.hljs-attr),
.md :deep(.hljs-variable),
.md :deep(.hljs-template-variable) {
    color: #1d4ed8;
}
.md :deep(.hljs-title),
.md :deep(.hljs-function),
.md :deep(.hljs-class .hljs-title) {
    color: #7e22ce;
}
.md :deep(.hljs-comment),
.md :deep(.hljs-quote) {
    color: var(--muted-foreground);
    font-style: italic;
}
.md :deep(.hljs-deletion) {
    color: #b91c1c;
}
:global(.dark) .md :deep(.hljs-keyword),
:global(.dark) .md :deep(.hljs-selector-tag),
:global(.dark) .md :deep(.hljs-literal) {
    color: #fb923c;
}
:global(.dark) .md :deep(.hljs-string),
:global(.dark) .md :deep(.hljs-regexp),
:global(.dark) .md :deep(.hljs-addition) {
    color: #4ade80;
}
:global(.dark) .md :deep(.hljs-number),
:global(.dark) .md :deep(.hljs-attr),
:global(.dark) .md :deep(.hljs-variable),
:global(.dark) .md :deep(.hljs-template-variable) {
    color: #7dd3fc;
}
:global(.dark) .md :deep(.hljs-title),
:global(.dark) .md :deep(.hljs-function) {
    color: #d8b4fe;
}
:global(.dark) .md :deep(.hljs-deletion) {
    color: #f87171;
}
</style>
