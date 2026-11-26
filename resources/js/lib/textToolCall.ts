/**
 * A local model sometimes writes a tool call as its answer, such as `team_send: { "text": "..." }`, instead of calling
 * the tool. Nothing runs and nothing is sent. This reads such an answer so the chat can show it as what it is.
 */
export type TextToolCall = {
    tool: string;
    to: string | null;
    where: string | null;
    text: string | null;
    input: Record<string, unknown>;
};

const SHAPE = /^\s*`*\s*([a-z][a-z0-9_]*)\s*:?\s*(\{[\s\S]*\})\s*`*\s*$/;

export function textToolCall(content: string | null): TextToolCall | null {
    const match = content?.match(SHAPE);
    if (!match) return null;

    let input: unknown;
    try {
        input = JSON.parse(match[2]);
    } catch {
        return null;
    }
    if (!input || typeof input !== 'object' || Array.isArray(input)) {
        return null;
    }

    const fields = input as Record<string, unknown>;
    const said = ['text', 'message', 'question', 'content'].find(
        (key) => typeof fields[key] === 'string',
    );
    const to = Array.isArray(fields.to)
        ? fields.to.map(String).join(', ')
        : typeof fields.to === 'string'
          ? fields.to
          : null;

    return {
        tool: match[1],
        to: to || null,
        where:
            typeof fields.conversation === 'string'
                ? fields.conversation
                : null,
        text: said ? (fields[said] as string) : null,
        input: fields,
    };
}
