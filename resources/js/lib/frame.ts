// Pages are HTML kept for a factory. They render in a sandboxed iframe with no network access and no
// access to the app. A page can talk back only through factory.send(), which the server treats as untrusted input.

const CSP =
    "default-src 'none'; img-src data: https:; style-src 'unsafe-inline'; script-src 'unsafe-inline'; font-src data:";

const BRIDGE = `
window.factory = { send: function (m) { parent.postMessage({ factory: "send", message: String(m).slice(0, 2000) }, "*"); } };
document.addEventListener("keydown", function (e) { if (e.key === "Escape") parent.postMessage({ factory: "escape" }, "*"); });
document.addEventListener("click", function (e) {
  var t = e.target && e.target.closest && e.target.closest("[data-send]");
  if (t) { e.preventDefault(); window.factory.send(t.getAttribute("data-send")); }
});`;

const BASE_CSS = `
body { font: 15px/1.6 system-ui, sans-serif; margin: 0; padding: 24px 28px 48px; color: var(--fg, inherit); background: var(--bg, transparent); }
h1, h2, h3 { line-height: 1.25; } a { color: var(--accent, #3b82f6); }
pre, code { font-family: ui-monospace, Menlo, monospace; font-size: 13px; }
pre { background: rgba(127,127,127,.14); padding: 12px 14px; border-radius: 8px; overflow: auto; }
button, [data-send] { cursor: pointer; font: inherit; padding: 6px 12px; border-radius: 8px; border: 1px solid rgba(127,127,127,.45); background: rgba(127,127,127,.14); color: inherit; }
table { border-collapse: collapse; } td, th { border: 1px solid rgba(127,127,127,.35); padding: 6px 10px; }`;

/** Whether a CSS color (any format the browser understands) is dark. */
export function isDarkColor(color: string): boolean {
    const ctx = document.createElement('canvas').getContext('2d');
    if (!ctx) return true;
    ctx.fillStyle = color;
    ctx.fillRect(0, 0, 1, 1);
    const [r, g, b] = ctx.getImageData(0, 0, 1, 1).data;

    return (0.2126 * r + 0.7152 * g + 0.0722 * b) / 255 < 0.5;
}

// The frame takes the app's colors so a page matches the theme, whether or not the system is in dark mode.
export function buildFrameHtml(
    html: string,
    vars: { fg: string; accent: string; bg: string },
): string {
    const scheme = isDarkColor(vars.bg) ? 'dark' : 'light';

    return `<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="${CSP}"><base target="_blank"><style>:root{color-scheme:${scheme};--fg:${vars.fg};--bg:${vars.bg};--accent:${vars.accent}}${BASE_CSS}</style></head><body>${html}<script>${BRIDGE}</script></body></html>`;
}

/** Accept only the one message shape the bridge sends. Anything else is ignored. */
export function parseFrameMessage(data: unknown): string | null {
    if (typeof data !== 'object' || data === null) return null;
    const d = data as { factory?: unknown; message?: unknown };
    if (d.factory !== 'send' || typeof d.message !== 'string') return null;
    const message = d.message.trim();
    return message ? message.slice(0, 2000) : null;
}

/** A page frame reports Esc so the app can take focus back from it. */
export function isFrameEscape(data: unknown): boolean {
    return (
        typeof data === 'object' &&
        data !== null &&
        (data as { factory?: unknown }).factory === 'escape'
    );
}
