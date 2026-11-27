import { useStorage } from '@vueuse/core';

export const SIZE_LIMITS = {
    list: { min: 180, max: 480, fallback: 272 },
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
    | 'hotkeys';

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
    const reset = (which: 'list' | 'agent') =>
        (sizes.value[which] = SIZE_LIMITS[which].fallback);

    return {
        panels,
        sizes,
        resize,
        reset,
        split,
        resizeSplit,
        resetSplit,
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
    '?': 'hotkeys',
};
