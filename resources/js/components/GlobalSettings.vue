<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { useEventListener } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import SettingsDialog from '@/components/factory/SettingsDialog.vue';
import { registerCommands } from '@/composables/useCommandPalette';
import {
    SETTINGS_KEYS,
    collectionHotkeys,
} from '@/composables/useFactoryLayout';
import type { SettingsTab } from '@/composables/useFactoryLayout';
import { useSettingsDialog } from '@/composables/useSettingsDialog';
import type { Command } from '@/lib/palette';
import type {
    ActivityView,
    AgentJobView,
    HarnessInfo,
    ChangeView,
    CollectionView,
    MetaView,
    ApprovalView,
    ContextInfo,
    CronView,
    DecisionView,
    JobView,
    PreferenceView,
    RoomSummary,
    PromptSection,
    SettingsPayload,
    SubagentDefaults,
    SubagentView,
    TraceTurn,
    UsageRow,
} from '@/types/factory';

type Bundle = {
    settings: SettingsPayload;
    team: { handle: string; name: string }[];
    prompt: PromptSection[];
    preferences: PreferenceView[];
    collections: CollectionView[];
    collaboration: { name: string; account: string };
    rooms: RoomSummary[];
    conversation_prompt: {
        text: string;
        custom: boolean;
        template: string;
        tokens: number;
    };
    jobs: JobView[];
    agent_jobs: AgentJobView[];
    harness_catalog: Record<string, HarnessInfo>;
    approvals: ApprovalView[];
    decisions: DecisionView[];
    commands: Record<string, string>;
    activity: ActivityView[];
    changes: ChangeView[];
    meta: MetaView | null;
    usage: Record<string, UsageRow[]>;
    traces: TraceTurn[];
    cron: CronView[];
    subagents: SubagentView[];
    subagent_defaults: SubagentDefaults;
    theme: string;
    can_manage: boolean;
};

const { open, tab, currentFactory, lastFactory, openSettings } =
    useSettingsDialog();
const page = usePage();
const links = computed(
    () =>
        (page.props.factoryLinks ?? []) as {
            uuid: string;
            name: string;
            project: string;
            collections: { key: string; name: string }[];
        }[],
);

// The factory the factory settings apply to: the open page's, else the one used last, else the first one the person can reach.
const factory = computed(() => {
    const reachable = (uuid: string | null) =>
        links.value.find((f) => f.uuid === uuid);

    return (
        reachable(currentFactory.value) ??
        reachable(lastFactory.value) ??
        links.value[0] ??
        null
    );
});
const base = computed(() =>
    factory.value ? `/factories/${factory.value.uuid}` : null,
);

// On a factory page the popup knows the open conversation: Compact now acts on it, and the Prompt tab shows its summary.
const onFactoryPage = computed(
    () =>
        !!currentFactory.value && currentFactory.value === factory.value?.uuid,
);
const openConversation = computed(() =>
    onFactoryPage.value
        ? ((page.props.conversation as { id: string } | null)?.id ?? null)
        : null,
);
const contextTokens = computed(() =>
    onFactoryPage.value
        ? ((page.props.context as ContextInfo | null)?.tokens ?? null)
        : null,
);
const settingsUrl = (from: string, extra = '') =>
    `${from}/settings?${openConversation.value ? `conversation=${openConversation.value}&` : ''}${extra}`;

const bundle = ref<Bundle | null>(null);
const load = async () => {
    if (!base.value) return (bundle.value = null);
    const response = await fetch(settingsUrl(base.value), {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
    });
    bundle.value = response.ok ? await response.json() : null;
};
watch([open, base], ([isOpen]) => isOpen && load());

// The arrows in the popup step through the team. The server remembers the agent shown, so a save acts on it, and a
// factory page behind the popup switches to the same agent.
const switchAgent = async (handle: string) => {
    const from = base.value;
    if (!from) return;
    const response = await fetch(
        `${from}/settings?m=${encodeURIComponent(handle)}`,
        { headers: { Accept: 'application/json' }, credentials: 'same-origin' },
    );
    if (!response.ok || base.value !== from) return;
    bundle.value = await response.json();
    if (currentFactory.value && currentFactory.value === factory.value?.uuid)
        router.get(from, { m: handle }, { preserveScroll: true });
};

// A factory page refetches its props whenever the factory reports activity. While the popup is open its lists follow:
// a scheduled job's last run, a new approval, the activity log. The settings being edited are left as they are, so a
// change that has not been saved is never overwritten.
const follow = async () => {
    const [from, editing] = [base.value, bundle.value];
    if (!open.value || !from || !editing) return;
    const response = await fetch(settingsUrl(from), {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
    });
    if (
        response.ok &&
        open.value &&
        base.value === from &&
        bundle.value === editing
    ) {
        bundle.value = {
            ...(await response.json()),
            settings: editing.settings,
        };
    }
};
watch(() => page.props, follow);

const errors = computed(
    () => (page.props.errors ?? {}) as Record<string, string>,
);

const COMMANDS: [SettingsTab, string, string][] = [
    ['agent', 'Agent name and lane', 'S'],
    ['context', 'Context and compaction', 'C'],
    ['model', 'Model', 'M'],
    ['prompt', 'Prompt', 'P'],
    ['tools', 'Tools', 'T'],
    ['jobs', 'Jobs', 'J'],
    ['preferences', 'Preferences', 'L'],
    ['harness', 'Harness', 'N'],
    ['commands', 'Commands', 'D'],
    ['cron', 'Cron jobs', 'R'],
    ['subagents', 'Subagents', 'G'],
    ['approvals', 'Approvals', 'A'],
    ['activity', 'Activity log', 'O'],
    ['changes', 'Change log', 'X'],
    ['traces', 'Traces', 'E'],
    ['usage', 'Usage', 'U'],
    ['theme', 'Theme and appearance', 'H'],
    ['hotkeys', 'Hotkeys', '?'],
];
// The open factory's collections, such as Notes: each has a Settings tab, a hotkey and a Cmd+K entry.
const collections = computed(() => factory.value?.collections ?? []);
const collectionKeys = computed(() => collectionHotkeys(collections.value));
registerCommands(() => [
    ...COMMANDS.map(([t, label, hint]): Command => ({
        id: `settings:${t}`,
        group: 'Settings',
        label,
        hint,
        run: () => openSettings(t),
    })),
    ...collections.value.map((c): Command => ({
        id: `settings:collection:${c.key}`,
        group: 'Settings',
        label: c.name,
        hint: (collectionKeys.value[c.key] ?? '').toUpperCase(),
        run: () => openSettings(`collection:${c.key}` as SettingsTab),
    })),
]);

// Esc closes settings, including while a field inside has focus. Another dialog on top (a confirmation) gets Esc first.
useEventListener(
    window,
    'keydown',
    (e: KeyboardEvent) => {
        if (e.key !== 'Escape' || !open.value || e.defaultPrevented) return;
        if (document.querySelectorAll('[role="dialog"]').length > 1) return;
        e.preventDefault();
        open.value = false;
    },
    { capture: true },
);

// Cmd+, opens settings from anywhere, including while typing. The letter keys work when no field has focus.
useEventListener(window, 'keydown', (e: KeyboardEvent) => {
    if ((e.metaKey || e.ctrlKey) && e.key === ',') {
        e.preventDefault();
        return openSettings();
    }

    const el = e.target as HTMLElement;
    if (
        ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName) ||
        e.metaKey ||
        e.ctrlKey ||
        e.altKey ||
        el.isContentEditable
    )
        return;

    const letter = e.key.toLowerCase();
    const collection = Object.entries(collectionKeys.value).find(
        ([, k]) => k === letter,
    )?.[0];
    const to =
        SETTINGS_KEYS[letter] ??
        (collection ? (`collection:${collection}` as SettingsTab) : undefined);
    if (to && (!e.shiftKey || e.key === '?')) {
        e.preventDefault();
        openSettings(to);
    } else if (e.key === ',') {
        e.preventDefault();
        openSettings();
    }
});
</script>

<template>
    <SettingsDialog
        v-model:open="open"
        v-model:tab="tab"
        :base="base"
        :factory-name="factory?.name ?? null"
        :can-manage="bundle?.can_manage ?? false"
        :settings="bundle?.settings"
        :team="bundle?.team"
        :prompt="bundle?.prompt"
        :preferences="bundle?.preferences"
        :collections="bundle?.collections"
        :collaboration="bundle?.collaboration"
        :rooms="bundle?.rooms"
        :conversation-prompt="bundle?.conversation_prompt"
        :jobs="bundle?.jobs"
        :agent-jobs="bundle?.agent_jobs"
        :harness-catalog="bundle?.harness_catalog"
        :conversation-id="openConversation"
        :context-tokens="contextTokens"
        :approvals="bundle?.approvals"
        :decisions="bundle?.decisions"
        :commands="bundle?.commands"
        :activity="bundle?.activity"
        :changes="bundle?.changes"
        :meta="bundle?.meta"
        :usage="bundle?.usage"
        :traces="bundle?.traces"
        :cron="bundle?.cron"
        :subagents="bundle?.subagents"
        :subagent-defaults="bundle?.subagent_defaults"
        :theme="bundle?.theme ?? 'default'"
        :errors="errors"
        @refresh="load"
        @agent="switchAgent"
    />
</template>
