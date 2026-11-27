import { useStorage } from '@vueuse/core';
import type { InjectionKey } from 'vue';
import type { BarId } from '@/lib/navbars';
import { DEFAULT_BARS, navItem } from '@/lib/navbars';
import type { ContextInfo, CostToday } from '@/types/factory';

const copy = (bars: Record<BarId, string[]>) =>
    JSON.parse(JSON.stringify(bars)) as Record<BarId, string[]>;

/** What sits in each bar. A layout choice for a person's browser, remembered locally like the pane sizes. */
const bars = useStorage<Record<BarId, string[]>>(
    'factory.navbars',
    copy(DEFAULT_BARS),
    undefined,
    { mergeDefaults: true },
);

export function useNavBars() {
    // Items this build no longer knows are skipped rather than shown blank.
    const itemsOf = (bar: BarId) =>
        (bars.value[bar] ?? []).filter((id) => navItem(id));

    const placed = (id: string) =>
        Object.values(bars.value).some((ids) => ids.includes(id));

    const add = (bar: BarId, id: string) => {
        const item = navItem(id);
        if (!item || (!item.repeatable && placed(id))) return;
        bars.value[bar] = [...(bars.value[bar] ?? []), id];
    };

    const remove = (bar: BarId, index: number) =>
        (bars.value[bar] = bars.value[bar].filter((_, i) => i !== index));

    /** Moves the item at `from` to position `to` of `toBar`. A `to` past the end appends. */
    const move = (fromBar: BarId, from: number, toBar: BarId, to: number) => {
        const source = [...bars.value[fromBar]];
        const [id] = source.splice(from, 1);
        if (id === undefined) return;
        const target = fromBar === toBar ? source : [...bars.value[toBar]];
        const at = fromBar === toBar && from < to ? to - 1 : to;
        target.splice(Math.max(0, Math.min(at, target.length)), 0, id);
        bars.value = { ...bars.value, [fromBar]: source, [toBar]: target };
    };

    const resetBar = (bar: BarId) => (bars.value[bar] = [...DEFAULT_BARS[bar]]);
    const resetAll = () => (bars.value = copy(DEFAULT_BARS));

    return { bars, itemsOf, placed, add, remove, move, resetBar, resetAll };
}

/** What the factory page hands its bars so any item can render in any bar. */
export type NavContext = {
    factoryName: string;
    project: string;
    cost: CostToday;
    waiting: number;
    working: { name: string }[];
    needsYou: { name: string; text: string | null } | null;
    said: { state: string; text: string | null } | null;
    nextJob: { name: string; in: string } | null;
    /** A job in progress, such as a template change in the meta-factory. */
    runningJob: { name: string; detail: string; href: string } | null;
    turnStatus: string | null;
    context: ContextInfo | null;
    hasConversation: boolean;
    hasAgent: boolean;
    somethingOpen: boolean;
    panels: { list: boolean; focus: boolean; agent: boolean };
    togglePanel: (which: 'list' | 'focus' | 'agent') => void;
    reviewWaiting: () => void;
    openPalette: () => void;
    openSettings: (tab?: string) => void;
    openTeam: () => void;
    newConversation: () => void;
    compact: () => void;
    unselect: () => void;
};

export const NAV_CONTEXT: InjectionKey<{ value: NavContext }> =
    Symbol('nav-context');
