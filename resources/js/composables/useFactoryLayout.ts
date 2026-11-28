import { useStorage } from '@vueuse/core';

export const SIZE_LIMITS = {
    list: { min: 180, max: 720, fallback: 272 },
    agent: { min: 320, max: 760, fallback: 416 },
} as const;

export const SPLIT = { min: 240, fallback: 560 } as const;

export type SettingsTab =
    | 'agent'
    | 'collaboration'
    | 'conversations'
    | 'convo'
    | 'context'
    | 'model'
    | 'prompt'
    | 'tools'
    | 'cron'
    | 'jobs'
    | 'subagents'
    | 'preferences'
    | 'approvals'
    | 'activity'
    | 'changes'
    | 'blueprints'
    | 'traces'
    | 'usage'
    | 'harness'
    | 'commands'
    | 'theme'
    | 'navbars'
    | 'hotkeys'
    /** One tab per collection the factory has, such as collection:notes. */
    | `collection:${string}`;

/** Layout choices for a person's browser. They are remembered locally and are not factory state. */
export function useFactoryLayout() {
    const panels = useStorage('factory.panels', {
        list: true,
        focus: true,
        agent: true,
    });
    const sizes = useStorage<{ list: number; agent: number }>('factory.sizes', {
        list: SIZE_LIMITS.list.fallback,
        agent: SIZE_LIMITS.agent.fallback,
    });

    // Width of the resources pane when it and the agent pane share the screen without the focus pane.
    const split = useStorage('factory.split', SPLIT.fallback);
    const resizeSplit = (delta: number) =>
        (split.value = Math.max(SPLIT.min, Math.round(split.value + delta)));
    const resetSplit = () => (split.value = SPLIT.fallback);

    const clamp = (which: 'list' | 'agent', value: number) =>
        Math.min(
            SIZE_LIMITS[which].max,
            Math.max(SIZE_LIMITS[which].min, Math.round(value)),
        );

    const resize = (which: 'list' | 'agent', delta: number) =>
        (sizes.value[which] = clamp(which, sizes.value[which] + delta));

    // A drag sets the width from the width it started at, so it tracks the pointer even past a limit.
    const from = { list: 0, agent: 0, split: 0 };
    const startResize = (which: 'list' | 'agent') =>
        (from[which] = sizes.value[which]);
    const dragResize = (which: 'list' | 'agent', offset: number) =>
        (sizes.value[which] = clamp(which, from[which] + offset));
    const startSplit = () => (from.split = split.value);
    const dragSplit = (offset: number) =>
        (split.value = Math.max(SPLIT.min, Math.round(from.split + offset)));
    const reset = (which: 'list' | 'agent') =>
        (sizes.value[which] = SIZE_LIMITS[which].fallback);

    return {
        panels,
        sizes,
        resize,
        reset,
        startResize,
        dragResize,
        split,
        resizeSplit,
        resetSplit,
        startSplit,
        dragSplit,
    };
}

export const SETTINGS_KEYS: Record<string, SettingsTab> = {
    s: 'agent',
    i: 'collaboration',
    v: 'conversations',
    k: 'convo',
    m: 'model',
    c: 'context',
    p: 'prompt',
    t: 'tools',
    j: 'jobs',
    l: 'preferences',
    n: 'harness',
    d: 'commands',
    r: 'cron',
    g: 'subagents',
    a: 'approvals',
    o: 'activity',
    b: 'blueprints',
    u: 'usage',
    e: 'traces',
    h: 'theme',
    y: 'navbars',
    '?': 'hotkeys',
};

/** The settings popup's sections, in order, with each tab's label and hotkey. */
export const SETTINGS_SECTIONS: {
    group: string;
    items: [SettingsTab, string, string][];
}[] = [
    { group: 'Essentials', items: [['agent', 'Agent', 'S']] },
    // The team as a whole: these are the same whichever agent is open.
    {
        group: 'Team',
        items: [
            ['collaboration', 'Collaboration', 'I'],
            ['conversations', 'Conversations', 'V'],
            ['convo', 'Convo Prompt', 'K'],
        ],
    },
    // The four things that decide what an agent does: what it remembers, what answers, what it is told, what it can call.
    {
        group: 'Core four',
        items: [
            ['context', 'Context', 'C'],
            ['model', 'Model', 'M'],
            ['prompt', 'Prompt', 'P'],
            ['tools', 'Tools', 'T'],
        ],
    },
    {
        group: 'Advanced',
        items: [
            ['cron', 'Cron', 'R'],
            ['jobs', 'Jobs', 'J'],
            ['subagents', 'Subagents', 'G'],
            ['preferences', 'Preferences', 'L'],
            ['approvals', 'Approvals', 'A'],
            ['activity', 'Activity', 'O'],
            ['changes', 'Changes', 'X'],
            ['blueprints', 'Blueprints', 'B'],
            ['traces', 'Traces', 'E'],
            ['usage', 'Usage', 'U'],
            ['harness', 'Harness', 'N'],
            ['commands', 'Commands', 'D'],
            ['theme', 'Theme', 'H'],
            ['navbars', 'Nav Bars', 'Y'],
            ['hotkeys', 'Hotkeys', '?'],
        ],
    },
];

/** The letters no settings tab or page hotkey has, given to a factory's collections in this order. */
const COLLECTION_KEYS = ['w', 'q', 'f', 'z'];

/**
 * A hotkey for each collection's Settings tab: its name's first letter when that is free, else the next free one of W, Q,
 * F and Z. Notes gets W, since N is the Harness tab. A fifth collection has no hotkey; Cmd+K still reaches it.
 */
export function collectionHotkeys(
    collections: { key: string; name: string }[],
): Record<string, string> {
    const free = [...COLLECTION_KEYS];
    const keys: Record<string, string> = {};
    for (const c of collections) {
        const first = c.name.charAt(0).toLowerCase();
        const letter = free.includes(first) ? first : free[0];
        if (!letter) break;
        keys[c.key] = letter;
        free.splice(free.indexOf(letter), 1);
    }

    return keys;
}
