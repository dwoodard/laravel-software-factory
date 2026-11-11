export type Command = {
    id: string;
    group: string;
    label: string;
    hint?: string;
    run: () => void;
};

/** Every character of the query must appear in order. Earlier and tighter matches score higher. Null means no match. */
export function score(query: string, text: string): number | null {
    const q = query.toLowerCase().trim();
    if (!q) return 0;
    const t = text.toLowerCase();

    const at = t.indexOf(q);
    if (at !== -1) return 1000 - at - (t.length - q.length) * 0.01;

    let pos = -1;
    let gaps = 0;
    for (const ch of q) {
        const next = t.indexOf(ch, pos + 1);
        if (next === -1) return null;
        gaps += pos === -1 ? 0 : next - pos - 1;
        pos = next;
    }
    return 500 - gaps - pos * 0.1;
}

export function search(commands: Command[], query: string): Command[] {
    return commands
        .map((c) => ({ c, s: score(query, `${c.group} ${c.label}`) }))
        .filter((x): x is { c: Command; s: number } => x.s !== null)
        .sort((a, b) => b.s - a.s)
        .map((x) => x.c);
}
