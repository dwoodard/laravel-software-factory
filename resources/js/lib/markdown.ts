import DOMPurify from 'dompurify';
import hljs from 'highlight.js/lib/core';
import bash from 'highlight.js/lib/languages/bash';
import css from 'highlight.js/lib/languages/css';
import diff from 'highlight.js/lib/languages/diff';
import javascript from 'highlight.js/lib/languages/javascript';
import json from 'highlight.js/lib/languages/json';
import markdown from 'highlight.js/lib/languages/markdown';
import php from 'highlight.js/lib/languages/php';
import python from 'highlight.js/lib/languages/python';
import sql from 'highlight.js/lib/languages/sql';
import typescript from 'highlight.js/lib/languages/typescript';
import xml from 'highlight.js/lib/languages/xml';
import yaml from 'highlight.js/lib/languages/yaml';
import MarkdownIt from 'markdown-it';

const languages = {
    bash,
    css,
    diff,
    javascript,
    json,
    markdown,
    php,
    python,
    sql,
    typescript,
    xml,
    yaml,
};
for (const [name, definition] of Object.entries(languages))
    hljs.registerLanguage(name, definition);
hljs.registerAliases(['sh', 'shell', 'zsh'], { languageName: 'bash' });
hljs.registerAliases(['js', 'jsx'], { languageName: 'javascript' });
hljs.registerAliases(['ts', 'tsx', 'vue'], { languageName: 'typescript' });
hljs.registerAliases(['html'], { languageName: 'xml' });
hljs.registerAliases(['yml'], { languageName: 'yaml' });

/** The highlight language for a file, by its extension or name. Null when there is none, so it shows as plain text. */
const BY_EXTENSION: Record<string, string> = {
    php: 'php',
    js: 'javascript',
    mjs: 'javascript',
    cjs: 'javascript',
    jsx: 'javascript',
    ts: 'typescript',
    tsx: 'typescript',
    mts: 'typescript',
    vue: 'xml',
    html: 'xml',
    htm: 'xml',
    xml: 'xml',
    svg: 'xml',
    json: 'json',
    yml: 'yaml',
    yaml: 'yaml',
    sh: 'bash',
    bash: 'bash',
    zsh: 'bash',
    css: 'css',
    scss: 'css',
    sql: 'sql',
    py: 'python',
    md: 'markdown',
    markdown: 'markdown',
    diff: 'diff',
    patch: 'diff',
};
export function languageFor(path: string): string | null {
    const name = path.split('/').pop()?.toLowerCase() ?? '';
    if (name === 'justfile' || name === 'dockerfile' || name.startsWith('.env'))
        return 'bash';
    return BY_EXTENSION[name.split('.').pop() ?? ''] ?? null;
}

/** Text larger than this is not highlighted: it would slow the page and nobody reads it by colour. */
const MAX_HIGHLIGHT = 300_000;

/**
 * Highlighted text as one HTML string per line, safe to insert (highlight.js escapes the text). The whole text is
 * highlighted at once so a comment or string across lines keeps its colour, then each line closes the spans still open
 * at its end and the next line opens them again. Null when there is no language for it.
 */
export function highlightLines(
    text: string,
    language: string | null,
): string[] | null {
    if (!language || !hljs.getLanguage(language) || text.length > MAX_HIGHLIGHT)
        return null;
    const html = hljs.highlight(text, { language, ignoreIllegals: true }).value;
    const lines: string[] = [];
    const open: string[] = [];
    let line = '';
    for (const part of html.split(/(<span[^>]*>|<\/span>|\n)/)) {
        if (part === '\n') {
            lines.push(line + '</span>'.repeat(open.length));
            line = open.join('');
        } else if (part.startsWith('<span')) {
            open.push(part);
            line += part;
        } else if (part === '</span>') {
            open.pop();
            line += part;
        } else line += part;
    }
    lines.push(line + '</span>'.repeat(open.length));

    return lines;
}

const escape = (text: string) =>
    text.replace(
        /[&<>"']/g,
        (c) =>
            ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;',
            })[c]!,
    );

// Raw HTML in the model's text is never rendered: html is off, and the result is sanitized again below.
const md = new MarkdownIt({ html: false, linkify: true, breaks: false });

md.renderer.rules.fence = (tokens, index) => {
    const token = tokens[index];
    const lang = token.info.trim().split(/\s+/)[0].toLowerCase();
    const body =
        lang && hljs.getLanguage(lang)
            ? hljs.highlight(token.content, {
                  language: lang,
                  ignoreIllegals: true,
              }).value
            : escape(token.content);

    return `<div class="md-code"><div class="md-code-bar"><span>${escape(lang || 'text')}</span><button type="button" data-copy>Copy</button></div><pre><code class="hljs">${body}</code></pre></div>`;
};
md.renderer.rules.table_open = () => '<div class="md-table"><table>';
md.renderer.rules.table_close = () => '</table></div>';

DOMPurify.addHook('afterSanitizeAttributes', (node) => {
    if (node.tagName === 'A') {
        node.setAttribute('target', '_blank');
        node.setAttribute('rel', 'noopener noreferrer nofollow');
    }
});

/** Markdown from an agent as HTML that is safe to insert. Falls back to escaped text where there is no browser. */
export function renderMarkdown(source: string): string {
    if (typeof window === 'undefined') return `<p>${escape(source)}</p>`;

    return DOMPurify.sanitize(md.render(source), {
        FORBID_TAGS: ['style', 'form', 'input', 'iframe'],
        FORBID_ATTR: ['style'],
    });
}

/** A one-line plain title from Markdown text: the first line without headings, list marks, emphasis or backticks. */
export function plainTitle(text: string, max = 120): string {
    const line =
        text
            .split('\n')
            .map((l) => l.trim())
            .find((l) => l !== '') ?? '';

    return line
        .replace(/^(#{1,6}\s+|[-*+>]\s+|\d+[.)]\s+)/, '')
        .replace(/(\*\*|__)(.+?)\1/g, '$2')
        .replace(/(\*|_)(.+?)\1/g, '$2')
        .replace(/`([^`]*)`/g, '$1')
        .trim()
        .slice(0, max);
}
