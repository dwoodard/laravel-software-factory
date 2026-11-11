import { useStorage } from '@vueuse/core';
import { ref } from 'vue';

export const SIZE_LIMITS = {
    list: { min: 180, max: 480, fallback: 272 },
    agent: { min: 320, max: 760, fallback: 416 },
} as const;

export type SettingsTab = 'agent' | 'model' | 'context' | 'tools' | 'cron' | 'approvals' | 'activity' | 'theme' | 'hotkeys';

/** Layout choices for a person's browser. They are remembered locally and are not factory state. */
export function useFactoryLayout() {
    const panels = useStorage('lsf.panels', { list: true, focus: true, agent: true });
    const sizes = useStorage<{ list: number; agent: number }>('lsf.sizes', { list: SIZE_LIMITS.list.fallback, agent: SIZE_LIMITS.agent.fallback });
    const settingsOpen = ref(false);
    const settingsTab = ref<SettingsTab>('agent');

    const clamp = (which: 'list' | 'agent', value: number) =>
        Math.min(SIZE_LIMITS[which].max, Math.max(SIZE_LIMITS[which].min, Math.round(value)));

    const resize = (which: 'list' | 'agent', delta: number) => (sizes.value[which] = clamp(which, sizes.value[which] + delta));
    const reset = (which: 'list' | 'agent') => (sizes.value[which] = SIZE_LIMITS[which].fallback);
    const openSettings = (tab: SettingsTab = settingsTab.value) => {
        settingsTab.value = tab;
        settingsOpen.value = true;
    };

    return { panels, sizes, settingsOpen, settingsTab, resize, reset, openSettings };
}

export const SETTINGS_KEYS: Record<string, SettingsTab> = {
    s: 'agent',
    m: 'model',
    c: 'context',
    t: 'tools',
    r: 'cron',
    a: 'approvals',
    o: 'activity',
    h: 'theme',
    '?': 'hotkeys',
};

export const HOTKEYS: [string, string][] = [
    ['Cmd+K', 'Command palette: jump to any page, work item, conversation or setting (Ctrl+K off macOS)'],
    ['[', 'Show or hide the resources pane'],
    ['\\', 'Show or hide the focus pane'],
    [']', 'Show or hide the agent pane'],
    ['1 to 9', 'Open the Nth page'],
    ["'", 'Close the open page or work item'],
    ['/', 'Go to the message box'],
    ['Cmd+, or ,', 'Open settings (Ctrl+, off macOS). Cmd+, also works while typing'],
    ['S M C T R A O', 'Settings: agent, model, context, tools, cron, approvals, activity'],
    ['?', 'Show this list'],
    ['Esc', 'Leave the message box or close settings'],
];
