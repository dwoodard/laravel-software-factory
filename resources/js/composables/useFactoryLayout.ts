import { useStorage } from '@vueuse/core';

export const SIZE_LIMITS = {
    list: { min: 180, max: 480, fallback: 272 },
    agent: { min: 320, max: 760, fallback: 416 },
} as const;

export const SPLIT = { min: 240, fallback: 560 } as const;

export type SettingsTab = 'agent' | 'model' | 'context' | 'tools' | 'cron' | 'subagents' | 'approvals' | 'activity' | 'traces' | 'usage' | 'theme' | 'hotkeys';

/** Layout choices for a person's browser. They are remembered locally and are not factory state. */
export function useFactoryLayout() {
    const panels = useStorage('factory.panels', { list: true, focus: true, agent: true });
    const sizes = useStorage<{ list: number; agent: number }>('factory.sizes', { list: SIZE_LIMITS.list.fallback, agent: SIZE_LIMITS.agent.fallback });

    // Width of the resources pane when it and the agent pane share the screen without the focus pane.
    const split = useStorage('factory.split', SPLIT.fallback);
    const resizeSplit = (delta: number) => (split.value = Math.max(SPLIT.min, Math.round(split.value + delta)));
    const resetSplit = () => (split.value = SPLIT.fallback);

    const clamp = (which: 'list' | 'agent', value: number) =>
        Math.min(SIZE_LIMITS[which].max, Math.max(SIZE_LIMITS[which].min, Math.round(value)));

    const resize = (which: 'list' | 'agent', delta: number) => (sizes.value[which] = clamp(which, sizes.value[which] + delta));
    const reset = (which: 'list' | 'agent') => (sizes.value[which] = SIZE_LIMITS[which].fallback);

    return { panels, sizes, resize, reset, split, resizeSplit, resetSplit };
}

export const SETTINGS_KEYS: Record<string, SettingsTab> = {
    s: 'agent',
    m: 'model',
    c: 'context',
    t: 'tools',
    r: 'cron',
    g: 'subagents',
    a: 'approvals',
    o: 'activity',
    u: 'usage',
    e: 'traces',
    h: 'theme',
    '?': 'hotkeys',
};

export const HOTKEYS: [string, string][] = [
    ['Cmd+K', 'Command palette: jump to any page, work item, conversation or setting (Ctrl+K off macOS)'],
    ['[', 'Show or hide the resources pane'],
    ['\\', 'Show or hide the focus pane'],
    [']', 'Show or hide the agent pane'],
    ['`', 'Open the agent team: switch agents or add a member'],
    ['1 to 9', 'Open the Nth page'],
    ["'", 'Close the open page or work item'],
    ['/', 'Go to the message box'],
    ['Cmd+, or ,', 'Open settings (Ctrl+, off macOS). Cmd+, also works while typing'],
    ['S M C T R A O E U H', 'Settings, from any page: agent and prompts, model, context, tools, cron, approvals, activity, traces, usage, theme (G for subagents)'],
    ['← →', 'In settings: the previous or next agent on the team'],
    ['?', 'Show this list'],
    ['Esc', 'Leave the message box or close settings'],
];
