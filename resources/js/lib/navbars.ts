import type { SettingsTab } from '@/composables/useFactoryLayout';
import { SETTINGS_SECTIONS } from '@/composables/useFactoryLayout';

/** The four bars of the factory page: the strip across the top and the header of each pane. */
export type BarId = 'global' | 'list' | 'focus' | 'agent';

/** Only the global and agent bars have a fixed title. The resources and focus bars start empty, for whoever builds the factory to fill. */
export const BARS: { id: BarId; label: string; title: string | null }[] = [
    { id: 'global', label: 'Global nav', title: 'Factory' },
    { id: 'list', label: 'Resources', title: null },
    { id: 'focus', label: 'Focus', title: null },
    { id: 'agent', label: 'Agent', title: 'Agent' },
];

export type NavItem = {
    id: string;
    group: 'Layout' | 'Agent controls' | 'Usage' | 'Settings shortcuts';
    label: string;
    description: string;
    /** A spacer can sit in a bar more than once. Everything else only once across all bars. */
    repeatable?: boolean;
};

export const SPACER = 'spacer';

const settingsItems: NavItem[] = SETTINGS_SECTIONS.flatMap((g) => g.items)
    .filter(([id]) => id !== 'navbars')
    .map(([id, label]) => ({
        id: `settings:${id}`,
        group: 'Settings shortcuts',
        label: `${label} settings`,
        description: `Opens settings at ${label}.`,
    }));

export const NAV_ITEMS: NavItem[] = [
    {
        id: SPACER,
        group: 'Layout',
        label: 'Spacer',
        description: 'Pushes what comes after it to the far end of the bar.',
        repeatable: true,
    },
    {
        id: 'panel-toggles',
        group: 'Layout',
        label: 'Panel toggles',
        description: 'Show or hide the resources, focus and agent panes.',
    },
    {
        id: 'team-status',
        group: 'Agent controls',
        label: 'Agent status',
        description:
            'Who is working, who needs you, and the next scheduled job.',
    },
    {
        id: 'turn-status',
        group: 'Agent controls',
        label: 'Turn status',
        description: 'Whether this agent is working, stopping, failed or idle.',
    },
    {
        id: 'switch-agent',
        group: 'Agent controls',
        label: 'Switch agent',
        description: 'Opens the agent team to switch agents or add one.',
    },
    {
        id: 'new-conversation',
        group: 'Agent controls',
        label: 'New conversation',
        description: 'Starts a new conversation with this agent.',
    },
    {
        id: 'compact',
        group: 'Agent controls',
        label: 'Compact now',
        description:
            'Summarizes the open conversation to free context, after you confirm.',
    },
    {
        id: 'waiting',
        group: 'Agent controls',
        label: 'Waiting for you',
        description:
            'Approvals and decisions that wait for you. Hidden when there are none.',
    },
    {
        id: 'commands',
        group: 'Agent controls',
        label: 'Commands',
        description: 'Opens the command palette (⌘K).',
    },
    {
        id: 'settings',
        group: 'Agent controls',
        label: 'Settings',
        description: 'Opens settings (⌘,).',
    },
    {
        id: 'spend-today',
        group: 'Usage',
        label: 'Spend today',
        description: "Today's spend across the factory.",
    },
    {
        id: 'tokens-today',
        group: 'Usage',
        label: 'Tokens today',
        description: 'Tokens used today, including ones without a price.',
    },
    {
        id: 'context',
        group: 'Usage',
        label: 'Context used',
        description: "How full the open conversation's context window is.",
    },
    {
        id: 'next-job',
        group: 'Usage',
        label: 'Next job',
        description: 'The next scheduled job and how long until it runs.',
    },
    ...settingsItems,
];

export const navItem = (id: string) => NAV_ITEMS.find((i) => i.id === id);

/** What each bar holds after its title until a person changes it. The resources and focus bars start empty. */
export const DEFAULT_BARS: Record<BarId, string[]> = {
    global: [
        'team-status',
        SPACER,
        'spend-today',
        'waiting',
        'commands',
        'settings',
    ],
    list: [],
    focus: [],
    agent: [SPACER, 'turn-status'],
};

export const settingsTabOf = (id: string): SettingsTab | null =>
    id.startsWith('settings:') ? (id.slice(9) as SettingsTab) : null;

/**
 * The sections of the resources pane. A section shows when the agent has it: a harness (pages, team, work-items) or the
 * one list it keeps (blueprints, a change log). A person adds and removes them for the agent, and orders them for the browser.
 */
export type SectionId =
    | 'blueprints'
    | 'changes'
    | 'pages'
    | 'conversations'
    | 'work-items';

export const SECTIONS: {
    id: SectionId;
    label: string;
    /** The harness that gives it, or null for a list the agent keeps. */
    harness: string | null;
    description: string;
}[] = [
    {
        id: 'blueprints',
        label: 'Blueprints',
        harness: null,
        description: 'The templates new factories start from. Meta-factory only.',
    },
    {
        id: 'changes',
        label: 'Change log',
        harness: null,
        description: "How the factory this agent owns has changed. Owners only.",
    },
    {
        id: 'pages',
        label: 'Pages',
        harness: 'pages',
        description:
            'The Pages harness: the agent reads, writes, moves and deletes pages.',
    },
    {
        id: 'conversations',
        label: 'Conversations',
        harness: 'team',
        description:
            'The Team harness: the agent talks with the team. Its conversations show here.',
    },
    {
        id: 'work-items',
        label: 'Work items',
        harness: 'work-items',
        description:
            "The Work items harness, with the factory's copy below it.",
    },
];

export const DEFAULT_SECTIONS: SectionId[] = SECTIONS.map((s) => s.id);
