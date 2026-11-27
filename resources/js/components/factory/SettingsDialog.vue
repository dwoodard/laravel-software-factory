<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import {
    CalendarClock,
    ChevronLeft,
    ChevronRight,
    Pencil,
    Play,
    Plus,
    Trash2,
} from '@lucide/vue';
import { useEventListener } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import AppearanceTabs from '@/components/AppearanceTabs.vue';
import DecisionCard from '@/components/factory/DecisionCard.vue';
import ContextMarkers from '@/components/factory/ContextMarkers.vue';
import CronPromptForm from '@/components/factory/CronPromptForm.vue';
import MarkdownContent from '@/components/factory/MarkdownContent.vue';
import ModelLoadBar from '@/components/factory/ModelLoadBar.vue';
import NavBarsSettings from '@/components/factory/NavBarsSettings.vue';
import type { SectionId } from '@/lib/navbars';
import { SECTIONS } from '@/lib/navbars';
import TeamSettings from '@/components/factory/TeamSettings.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { confirmAction } from '@/composables/useConfirm';
import { useModelLoad } from '@/composables/useModelLoad';
import {
    SETTINGS_SECTIONS,
    collectionHotkeys,
} from '@/composables/useFactoryLayout';
import type { SettingsTab } from '@/composables/useFactoryLayout';
import { describeCron } from '@/lib/cron';
import { ago } from '@/lib/time';
import type {
    ActivityView,
    AgentJobView,
    HarnessInfo,
    BlueprintVersionView,
    ChangeView,
    CollectionRecordView,
    CollectionView,
    MetaFactoryRow,
    MetaView,
    ApprovalView,
    DecisionView,
    CronView,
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

const open = defineModel<boolean>('open', { required: true });
const tab = defineModel<SettingsTab>('tab', { required: true });

const props = defineProps<{
    base: string | null;
    factoryName: string | null;
    canManage: boolean;
    settings?: SettingsPayload;
    team?: { handle: string; name: string }[];
    prompt?: PromptSection[];
    preferences?: PreferenceView[];
    collections?: CollectionView[];
    collaboration?: { name: string; account: string };
    rooms?: RoomSummary[];
    conversationPrompt?: {
        text: string;
        custom: boolean;
        template: string;
        tokens: number;
    };
    jobs?: JobView[];
    /** Every harness by group: its key and what it does. */
    harnessCatalog?: Record<string, HarnessInfo>;
    /** The open agent's own jobs: prebuilt workflows it runs. */
    agentJobs?: AgentJobView[];
    /** The conversation open on the factory page behind the popup, which Compact now acts on. */
    conversationId?: string | null;
    /** About how many tokens that conversation takes up now. */
    contextTokens?: number | null;
    theme: string;
    approvals?: ApprovalView[];
    decisions?: DecisionView[];
    /** The project's named commands, such as setup and test. */
    commands?: Record<string, string>;
    activity?: ActivityView[];
    changes?: ChangeView[];
    /** Only in the meta-factory: the blueprints and the factories it reaches. */
    meta?: MetaView | null;
    usage?: Record<string, UsageRow[]>;
    traces?: TraceTurn[];
    cron?: CronView[];
    subagents?: SubagentView[];
    subagentDefaults?: SubagentDefaults;
    errors: Record<string, string>;
}>();
const emit = defineEmits<{ refresh: []; agent: [handle: string] }>();
const HOTKEYS = computed(
    () => (usePage().props.hotkeys ?? []) as [string, string][],
);

// The popup is one agent's setup. The arrows step to the agent before or after it on the team, and wrap at the ends.
const step = (by: number) => {
    const team = props.team ?? [];
    const at = team.findIndex(
        (m) => m.handle === props.settings?.agent?.handle,
    );
    if (team.length > 1 && at !== -1)
        emit('agent', team[(at + by + team.length) % team.length].handle);
};
useEventListener(window, 'keydown', (e: KeyboardEvent) => {
    const el = e.target as HTMLElement;
    if (
        !open.value ||
        !['ArrowLeft', 'ArrowRight'].includes(e.key) ||
        e.metaKey ||
        e.ctrlKey ||
        e.altKey ||
        e.shiftKey
    )
        return;
    if (
        ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName) ||
        el.isContentEditable ||
        document.querySelectorAll('[role="dialog"]').length > 1
    )
        return;
    e.preventDefault();
    step(e.key === 'ArrowLeft' ? -1 : 1);
});

const usageDays = ref('7');
const usageRows = computed(() => props.usage?.[usageDays.value] ?? []);

const traceSearch = ref('');
const traceFilter = ref<'all' | 'tools' | 'errors' | 'subagent'>('all');
const traceWithin = ref(0);
const visibleTraces = computed(() => {
    const q = traceSearch.value.trim().toLowerCase();
    const since = traceWithin.value
        ? Date.now() - traceWithin.value * 60_000
        : 0;

    return (props.traces ?? []).filter((turn) => {
        if (since && new Date(turn.at).getTime() < since) return false;
        if (traceFilter.value === 'tools' && !turn.tools.length) return false;
        if (
            traceFilter.value === 'errors' &&
            !turn.tools.some((t) => t.status !== 'completed' || t.error)
        )
            return false;
        if (
            traceFilter.value === 'subagent' &&
            !turn.tools.some((t) => t.subagent)
        )
            return false;
        if (!q) return true;

        return [
            turn.conversation,
            turn.provider,
            turn.model,
            ...turn.tools.flatMap((t) => [t.tool, t.status, t.error ?? '']),
        ].some((s) => s.toLowerCase().includes(q));
    });
});

const sections = SETTINGS_SECTIONS;

const FACTORY_TABS: SettingsTab[] = [
    'agent',
    'collaboration',
    'conversations',
    'convo',
    'model',
    'context',
    'prompt',
    'tools',
    'cron',
    'jobs',
    'subagents',
    'preferences',
    'approvals',
    'activity',
    'changes',
    'blueprints',
    'traces',
    'usage',
    'harness',
    'commands',
];
// Without a factory only the personal tabs make sense. Each collection the factory has gets a tab of its own, named
// after it, right after Preferences.
const collectionTabs = computed<[SettingsTab, string, string][]>(() =>
    props.base
        ? (props.collections ?? []).map((c) => [
              `collection:${c.key}` as SettingsTab,
              c.name,
              (
                  collectionHotkeys(props.collections ?? [])[c.key] ?? ''
              ).toUpperCase(),
          ])
        : [],
);
const visibleSections = computed(() =>
    sections
        .map((g) => ({
            ...g,
            items: g.items
                .filter(
                    ([id]) =>
                        (props.base || !FACTORY_TABS.includes(id)) &&
                        (id !== 'blueprints' || !!props.meta),
                )
                .flatMap((item) =>
                    item[0] === 'preferences'
                        ? [item, ...collectionTabs.value]
                        : [item],
                ),
        }))
        .filter((g) => g.items.length),
);
const openCollection = computed(() =>
    (props.collections ?? []).find((c) => tab.value === `collection:${c.key}`),
);
watch(
    () => props.base,
    (b) =>
        !b &&
        (FACTORY_TABS.includes(tab.value) ||
            tab.value.startsWith('collection:')) &&
        (tab.value = 'theme'),
);

const form = ref({
    name: '',
    lane: '',
    duty: 'none',
    runtime: 'laravel-ai',
    instructions: '',
    provider: '',
    model: '',
    reasoning: '',
    window: 32768,
    compact: 70,
    force: 90,
    bar: 'inline',
    compaction: true,
    chatLines: 0,
});
const promptReason = ref('');
const cronForm = ref({ name: '', schedule: '*/15 * * * *', prompt: '' });
const toolSearch = ref('');
type ModelOption = {
    id: string;
    tools: boolean | null;
    vision?: boolean | null;
    loaded?: boolean | null;
    context?: number | null;
};
type ProviderList = {
    name: string;
    local: boolean;
    configured: boolean;
    models: ModelOption[];
};
const providers = ref<ProviderList[]>([]);
const loadingModels = ref(false);
const modelFilter = ref('');

watch(
    () => props.settings?.agent,
    (a) => {
        if (!a) return;
        form.value = {
            name: a.name,
            lane: a.lane ?? '',
            duty: a.duty ?? 'none',
            runtime: a.runtime,
            instructions: a.instructions ?? '',
            provider: a.provider ?? '',
            model: a.model ?? '',
            reasoning: a.reasoning ?? '',
            window: a.context.window,
            compact: a.context.compact_at_pct,
            force: a.context.force_at_pct,
            bar: a.context.bar,
            compaction: a.context.compaction,
            chatLines: a.context.chat_lines,
        };
    },
    { immediate: true },
);

async function loadModels(refresh = false) {
    if (!props.base) return;
    loadingModels.value = true;
    try {
        const res = await fetch(
            `${props.base}/models${refresh ? '?refresh=1' : ''}`,
            {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            },
        );
        if (res.ok) providers.value = (await res.json()).providers;
    } finally {
        loadingModels.value = false;
    }
}

type RuntimeStatus = {
    runtime: string;
    signed_in: boolean;
    command: string;
    models: { id: string; label: string }[];
};
const runtimeStatus = ref<RuntimeStatus | null>(null);
const checkingRuntime = ref(false);

async function checkRuntime(refresh = false) {
    if (!props.base || form.value.runtime === 'laravel-ai') return;
    const asked = form.value.runtime;
    checkingRuntime.value = true;
    try {
        const res = await fetch(
            `${props.base}/runtime-status?runtime=${asked}${refresh ? '&refresh=1' : ''}`,
            {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            },
        );
        // The person may have picked another runtime while this was running. Keep only the answer that is still asked for.
        if (res.ok && form.value.runtime === asked) {
            runtimeStatus.value = await res.json();
            // A model saved for another runtime is not one of this CLI's, so it falls back to the CLI's default instead of being sent to it.
            const models = runtimeStatus.value?.models ?? [];
            if (
                models.length &&
                form.value.model &&
                !models.some((m) => m.id === form.value.model)
            )
                form.value.model = '';
        }
    } finally {
        checkingRuntime.value = false;
    }
}

watch(
    () => [open.value, tab.value, form.value.runtime],
    () => {
        runtimeStatus.value = null;
        if (open.value && tab.value === 'model') void checkRuntime();
    },
);

watch(
    () => [open.value, tab.value],
    () => {
        if (open.value && tab.value === 'model' && !providers.value.length)
            void loadModels();
    },
);

const configuredProviders = computed(() =>
    providers.value.filter((p) => p.configured),
);
const activeProvider = computed(
    () => form.value.provider || props.settings?.agent?.defaults.provider || '',
);
const modelOptions = computed<ModelOption[]>(() => {
    const listed =
        providers.value.find((p) => p.name === activeProvider.value)?.models ??
        [];
    // A model saved earlier that the provider no longer lists must stay selectable, not silently disappear.
    return form.value.model && !listed.some((m) => m.id === form.value.model)
        ? [{ id: form.value.model, tools: null }, ...listed]
        : listed;
});
const visibleModels = computed(() =>
    modelOptions.value.filter(
        (m) =>
            m.id === form.value.model ||
            m.id.toLowerCase().includes(modelFilter.value.toLowerCase()),
    ),
);
const selectedModel = computed(() =>
    modelOptions.value.find((m) => m.id === form.value.model),
);
const defaultNoTools = computed(() => {
    const model = props.settings?.agent?.defaults.model;
    return (
        !!model &&
        providers.value
            .find((p) => p.name === activeProvider.value)
            ?.models.find((m) => m.id === model)?.tools === false
    );
});
// --- loading a local model with progress ---------------------------------------------------------------------------
const polling = ref(false);
// The model that would be used: the one chosen, or the factory default when Provider and Model are both left on Default.
const effectiveModel = computed(
    () =>
        form.value.model ||
        (!form.value.provider
            ? (props.settings?.agent?.defaults.model ?? '')
            : ''),
);
const picked = computed(() =>
    effectiveModel.value
        ? { provider: activeProvider.value, model: effectiveModel.value }
        : null,
);
const { load: pickedLoad, offset: pickedOffset } = useModelLoad(
    () => props.base ?? '',
    () => polling.value,
    () => picked.value,
);
const activeEntry = computed(() =>
    providers.value.find((p) => p.name === activeProvider.value),
);
// Only for a local provider, only for an owner, and only for a model that is not already known to be loaded.
const canLoad = computed(
    () =>
        !!props.base &&
        props.canManage &&
        !!effectiveModel.value &&
        !!activeEntry.value?.local &&
        activeEntry.value.models.find((m) => m.id === effectiveModel.value)
            ?.loaded !== true,
);

const xsrf = () =>
    decodeURIComponent(
        document.cookie
            .split('; ')
            .find((c) => c.startsWith('XSRF-TOKEN='))
            ?.split('=')[1] ?? '',
    );
const startLoad = async () => {
    if (!picked.value || !props.base) return;
    const response = await fetch(`${props.base}/model-load`, {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': xsrf(),
        },
        credentials: 'same-origin',
        body: JSON.stringify(picked.value),
    });
    if (response.ok) polling.value = true;
    else
        toast.error(
            (await response.json().catch(() => ({}))).message ??
                'That model could not be loaded.',
        );
};
// When the load ends, stop following it and refresh the list so "loaded" shows.
watch(pickedLoad, (state) => {
    if (!polling.value || !state || state.status === 'loading') return;
    polling.value = false;
    if (state.status === 'loaded') {
        toast.success(`${state.model} is loaded.`);
        void loadModels(true);
    }
});

const toolView = ref<'title' | 'description' | 'params'>('title');
const toolViews = [
    ['title', 'Title only'],
    ['description', 'Description'],
    ['params', 'Params'],
] as const;
const toolGroups = computed(() => {
    const q = toolSearch.value.trim().toLowerCase();
    const groups = new Map<
        string,
        NonNullable<typeof props.settings>['tools']
    >();
    for (const t of props.settings?.tools ?? []) {
        // "Title only" shows names alone, so it searches names alone. The other views also search what they show.
        const searched =
            toolView.value === 'title'
                ? [t.name]
                : [t.name, t.description ?? '', t.group];
        if (q && !searched.some((v) => v.toLowerCase().includes(q))) continue;
        groups.set(t.group, [...(groups.get(t.group) ?? []), t]);
    }

    return [...groups].map(([group, tools]) => ({
        group,
        tools,
        on: tools.filter((t) => t.enabled).length,
    }));
});
const options = {
    preserveScroll: true,
    preserveState: true,
    onSuccess: () => emit('refresh'),
};
// Same, and it says so: a saved change shows a message, and a refused one shows why.
const saved = (message: string) => ({
    ...options,
    onSuccess: () => {
        emit('refresh');
        toast.success(message);
    },
    onError: (errors: Record<string, string>) =>
        toast.error(
            String(Object.values(errors)[0] ?? 'That could not be saved.'),
        ),
});

const saveAgent = (
    data: Parameters<typeof router.patch>[1],
    message = 'Saved. It applies from the next message.',
) => router.patch(`${props.base}/agent`, data, saved(message));
const saveTools = (tools: { id: number; enabled: boolean }[]) =>
    router.put(`${props.base}/agent/tools`, { tools }, saved('Tools updated.'));
const toggleTool = (id: number, enabled: boolean) =>
    saveTools(
        (props.settings?.tools ?? []).map((t) => ({
            id: t.id,
            enabled: t.id === id ? enabled : t.enabled,
        })),
    );

// A harness is a bundle of tools the agent gets together. Each tool group is one harness, and its switch turns every tool in
// the group on or off through the same endpoint as the Tools tab, so the server's rules (such as approval) still apply.
// Each harness's key and what it lets an agent do come from the server, so the Harness tab and a blueprint's system
// view say the same thing.
const coreHarness = computed(() =>
    Object.entries(props.harnessCatalog ?? {}).find(([, h]) => h.core),
);
const harnesses = computed(() => {
    const groups = new Map<
        string,
        NonNullable<typeof props.settings>['tools']
    >();
    for (const t of props.settings?.tools ?? [])
        groups.set(t.group, [...(groups.get(t.group) ?? []), t]);

    return [...groups].map(([group, tools]) => ({
        group,
        tools,
        on: tools.filter((t) => t.enabled).length,
        key: props.harnessCatalog?.[group]?.key ?? null,
        about: props.harnessCatalog?.[group]?.about ?? '',
    }));
});
// The Harness tab's filter: a harness matches on its name, key, what it does, or any of its tools' names.
const harnessSearch = ref('');
const shownHarnesses = computed(() => {
    const q = harnessSearch.value.trim().toLowerCase();
    if (!q) return harnesses.value;
    return harnesses.value.filter((h) =>
        [h.group, h.key ?? '', h.about, ...h.tools.map((t) => t.name)].some(
            (text) => text.toLowerCase().includes(q),
        ),
    );
});
const toggleHarness = (group: string, enabled: boolean) =>
    saveTools(
        (props.settings?.tools ?? []).map((t) => ({
            id: t.id,
            enabled: t.group === group ? enabled : t.enabled,
        })),
    );

// The resources pane's sections for this agent, for Nav Bars: which it has, and which it can be given. A harness section is
// switched like the Harness tab; a list section sets the one list the agent keeps.
const sectionState = computed(() => {
    const agent = props.settings?.agent;
    const harnessOn = (key: string | null) =>
        harnesses.value.some((h) => h.key === key && h.on > 0);
    return Object.fromEntries(
        SECTIONS.map((s) => [
            s.id,
            s.harness
                ? {
                      on: harnessOn(s.harness),
                      can: harnesses.value.some((h) => h.key === s.harness),
                  }
                : {
                      on: agent?.list === s.id,
                      can: !!agent?.lists.includes(s.id),
                  },
        ]),
    ) as Record<SectionId, { on: boolean; can: boolean }>;
});
const setSection = (id: SectionId, on: boolean) => {
    const section = SECTIONS.find((s) => s.id === id)!;
    const harness = harnesses.value.find((h) => h.key === section.harness);
    if (harness) return toggleHarness(harness.group, on);
    router.put(
        `${props.base}/agent/list`,
        { list: on ? id : null },
        saved(on ? `${section.label} added.` : `${section.label} removed.`),
    );
};

// The cron form: null is closed, 'new' adds a prompt, a number edits that one.
const cronEditing = ref<'new' | number | null>(null);
const openCronForm = (job?: CronView) => {
    cronEditing.value = job ? job.id : 'new';
    cronForm.value = job
        ? { name: job.name, schedule: job.schedule, prompt: job.prompt }
        : { name: '', schedule: '*/15 * * * *', prompt: '' };
};
const closeCronForm = () => (cronEditing.value = null);
const saveCron = () => {
    const after = {
        ...options,
        onSuccess: () => {
            closeCronForm();
            emit('refresh');
        },
    };
    if (cronEditing.value === 'new') {
        router.post(`${props.base}/cron`, cronForm.value, after);
    } else if (cronEditing.value !== null) {
        router.patch(
            `${props.base}/cron/${cronEditing.value}`,
            cronForm.value,
            after,
        );
    }
};
const toggleCron = (job: CronView) =>
    router.patch(
        `${props.base}/cron/${job.id}`,
        { enabled: !job.enabled },
        options,
    );
const runCron = (job: CronView) =>
    router.post(`${props.base}/cron/${job.id}/run`, {}, options);
const removeCron = async (job: CronView) => {
    const ok = await confirmAction({
        title: `Delete "${job.name}"?`,
        description: 'The scheduled job stops running. This cannot be undone.',
        confirmLabel: 'Delete',
        destructive: true,
    });
    if (ok) router.delete(`${props.base}/cron/${job.id}`, options);
};
const cancelSubagent = (run: SubagentView) =>
    router.post(`${props.base}/subagents/${run.id}/cancel`, {}, options);
const active = (run: SubagentView) =>
    ['pending', 'running'].includes(run.status);
// A delete or dismissal in the activity log, most often an agent's, put back by a person.
const undo = (event: ActivityView) =>
    router.post(
        `${props.base}/activity/${event.id}/undo`,
        {},
        saved('Put back.'),
    );
// The meta-factory: a person activates or retires a blueprint version, and moves a running factory to a newer one.
const openBlueprint = ref<string | null>(null);
const activateBlueprint = (key: string, v: BlueprintVersionView) =>
    router.post(
        `${props.base}/blueprints/${key}/${v.version}/activate`,
        {},
        saved(`${key} v${v.version} is active. New factories start from it.`),
    );
const retireBlueprint = async (key: string, v: BlueprintVersionView) => {
    const ok = await confirmAction({
        title: `Retire ${key} v${v.version}?`,
        description:
            v.status === 'active'
                ? 'No new factory can start from this blueprint until a person activates a version. Running factories keep what they have.'
                : 'The draft will not be offered again. Its record stays in the change log.',
        confirmLabel: 'Retire',
        destructive: true,
    });
    if (ok)
        router.post(
            `${props.base}/blueprints/${key}/${v.version}/retire`,
            {},
            saved(`${key} v${v.version} retired.`),
        );
};
const upgradeFactory = async (row: MetaFactoryRow) => {
    const ok = await confirmAction({
        title: `Upgrade ${row.name} to ${row.blueprint?.key} v${row.newer_blueprint}?`,
        description:
            "Its team gets the version's runtime, model, prompts, tools and duties, and any member the version adds. Its mission and the members it added itself are kept. Each change is written in its change log.",
        confirmLabel: 'Upgrade',
    });
    if (ok)
        router.post(
            `${props.base}/meta/factories/${row.uuid}/upgrade`,
            { version: row.newer_blueprint },
            saved(`${row.name} upgraded.`),
        );
};

const decide = (approval: ApprovalView, decision: 'approve' | 'deny') =>
    router.post(
        `${props.base}/approvals/${approval.id}/decide`,
        { decision },
        options,
    );

// The project's named commands. A project owner writes them, and that is the approval for agents to run exactly these in
// a factory's working copy without asking each time. Saving an empty box removes that command.
const commandsForm = ref({ setup: '', test: '' });
watch(
    () => props.commands,
    (c) =>
        (commandsForm.value = {
            setup: c?.setup ?? '',
            test: c?.test ?? '',
        }),
    { immediate: true, deep: true },
);
const saveCommands = () =>
    router.patch(
        `${props.base}/commands`,
        { commands: { ...commandsForm.value } },
        saved('Commands saved.'),
    );

const at = (v: string | null) => (v ? new Date(v).toLocaleString() : 'never');
// Schedules are in UTC, so a job's last run is shown in UTC too, with how long ago it was.
const atUtc = (v: string | null) =>
    v
        ? `${new Date(v).toISOString().slice(0, 16).replace('T', ' ')} UTC (${ago(v) === 'now' ? 'just now' : `${ago(v)} ago`})`
        : 'never';
// --- context: the markers save as they are let go, and a summary can be asked for now
const saveMarkers = () =>
    saveAgent(
        {
            context: {
                compact_at_pct: Number(form.value.compact),
                force_at_pct: Number(form.value.force),
            },
        },
        'Thresholds saved.',
    );
const toggleCompaction = () => {
    form.value.compaction = !form.value.compaction;
    saveAgent(
        { context: { compaction: form.value.compaction } },
        form.value.compaction
            ? 'Automatic compaction is on.'
            : 'Automatic compaction is off.',
    );
};
const compacting = ref(false);
const compactNow = () => {
    if (!props.conversationId) return;
    compacting.value = true;
    router.post(
        `${props.base}/conversations/${props.conversationId}/compact`,
        {},
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (page) => {
                const done = (
                    page.props.flash as { compacted?: boolean } | undefined
                )?.compacted;
                if (done === false)
                    toast.message(
                        'Nothing to summarize yet: the conversation is only its last exchange.',
                    );
                else toast.success('Older messages were summarized.');
                emit('refresh');
            },
            onError: (e) =>
                toast.error(
                    String(
                        Object.values(e)[0] ??
                            'Could not compact the conversation.',
                    ),
                ),
            onFinish: () => (compacting.value = false),
        },
    );
};
const newContext = () =>
    router.post(
        `${props.base}/conversations`,
        {},
        {
            onSuccess: () => {
                open.value = false;
                toast.success(
                    'New conversation: the agent starts with an empty context.',
                );
            },
        },
    );

// --- prompt: every section the agent is told, the agent's own one editable
const promptView = ref<'rendered' | 'edit'>('rendered');
const promptTokens = computed(() =>
    (props.prompt ?? []).reduce((sum, section) => sum + section.tokens, 0),
);
const shortCount = (n: number) =>
    n >= 1000 ? `${+(n / 1000).toFixed(1)}k` : String(n);

// --- preferences
const preferenceText = ref('');
const addPreference = () =>
    router.post(
        `${props.base}/preferences`,
        { text: preferenceText.value },
        {
            ...options,
            onSuccess: () => {
                preferenceText.value = '';
                emit('refresh');
            },
            onError: (e) =>
                toast.error(
                    String(Object.values(e)[0] ?? 'Could not save that.'),
                ),
        },
    );
const editingPreference = ref<{ id: number; text: string } | null>(null);
const savePreference = () =>
    editingPreference.value &&
    router.patch(
        `${props.base}/preferences/${editingPreference.value.id}`,
        { text: editingPreference.value.text },
        {
            ...options,
            onSuccess: () => {
                editingPreference.value = null;
                emit('refresh');
            },
        },
    );
const removePreference = (p: PreferenceView) =>
    router.delete(`${props.base}/preferences/${p.id}`, options);

// --- collections
// The record's name in the list: its first text field, or its number.
const recordTitle = (c: CollectionView, r: CollectionRecordView) => {
    const f = c.fields.find((x) => x.type === 'text' && r[x.name]);

    return f ? String(r[f.name]) : `#${r.id}`;
};
// The field a record is named by in its card's heading: the first text field.
const titleField = (c: CollectionView) =>
    c.fields.find((x) => x.type === 'text')?.name ?? null;
const removeRecord = async (c: CollectionView, r: CollectionRecordView) =>
    (await confirmAction({
        title: `Delete "${recordTitle(c, r)}"?`,
        description: `The record leaves ${c.name} for good. This cannot be undone.`,
        confirmLabel: 'Delete',
        destructive: true,
    })) &&
    router.delete(`${props.base}/collections/${c.key}/records/${r.id}`, {
        ...options,
        onSuccess: () => emit('refresh'),
        onError: (e) =>
            toast.error(
                String(Object.values(e)[0] ?? 'Could not delete that.'),
            ),
    });

// --- jobs
// One of the open agent's code-only jobs, run now by a person.
const runAgentJob = (job: AgentJobView) =>
    router.post(
        `${props.base}/jobs/${job.key}/run`,
        { agent: props.settings?.agent?.handle },
        saved(`${job.name} ran.`),
    );
// The meta-factory: the factory that builds template changes, and retiring a factory.
const setBuilder = (uuid: string) =>
    router.put(
        `${props.base}/meta/builder`,
        { factory: uuid || null },
        saved(
            uuid
                ? 'Template changes are built there now.'
                : 'No factory builds template changes now.',
        ),
    );
const retireFactory = async (f: MetaFactoryRow) => {
    const ok = await confirmAction({
        title: `Retire ${f.name}?`,
        description:
            'It starts no more work and its scheduled jobs are switched off. Nothing is deleted; restore it from its page.',
        confirmLabel: 'Retire',
        destructive: true,
    });
    if (ok)
        router.post(
            `/factories/${f.uuid}/retire`,
            {},
            saved(`${f.name} retired.`),
        );
};

const openJob = (job: JobView) => {
    open.value = false;
    router.get(props.base ?? '', { item: job.item });
};
const jobTime = (job: JobView) =>
    job.started_at && job.finished_at
        ? `${Math.max(0, Math.round((new Date(job.finished_at).getTime() - new Date(job.started_at).getTime()) / 1000))}s`
        : '';

// The factory tools an agent on the Claude CLI is given: the ones switched on, without the file readers the CLI has itself.
const cliToolCount = computed(
    () =>
        (props.settings?.tools ?? []).filter(
            (t) =>
                t.enabled &&
                t.approved &&
                !['list_files', 'read_file', 'search_files'].includes(t.name),
        ).length,
);

const err = (key: string) => props.errors[key];
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="max-h-[85vh] w-[min(56rem,95vw)] max-w-none overflow-hidden p-0 sm:max-w-none"
            @close-auto-focus.prevent
        >
            <DialogHeader
                class="flex-row items-center gap-3 border-b px-6 py-4"
            >
                <DialogTitle
                    >{{ factoryName ? `Settings · ${factoryName}` : 'Settings'
                    }}<span
                        v-if="settings?.agent"
                        class="font-normal text-muted-foreground"
                    >
                        · {{ settings.agent.name }} ({{
                            settings.agent.role === 'lead'
                                ? 'lead'
                                : settings.agent.handle
                        }})</span
                    ></DialogTitle
                >
                <div
                    v-if="settings?.agent && (team ?? []).length > 1"
                    class="flex items-center gap-1"
                >
                    <Button
                        size="icon"
                        variant="ghost"
                        class="size-7"
                        aria-label="Previous agent"
                        title="Previous agent (←)"
                        @click="step(-1)"
                        ><ChevronLeft class="size-4"
                    /></Button>
                    <Button
                        size="icon"
                        variant="ghost"
                        class="size-7"
                        aria-label="Next agent"
                        title="Next agent (→)"
                        @click="step(1)"
                        ><ChevronRight class="size-4"
                    /></Button>
                </div>
            </DialogHeader>

            <div class="grid min-h-[28rem] grid-cols-[11rem_minmax(0,1fr)]">
                <nav
                    class="max-h-[calc(85vh-5rem)] overflow-y-auto border-r py-2"
                    aria-label="Settings sections"
                >
                    <template v-for="g in visibleSections" :key="g.group">
                        <p
                            class="px-5 pt-3 pb-1 text-[11px] font-medium tracking-wider text-muted-foreground uppercase"
                        >
                            {{ g.group }}
                        </p>
                        <button
                            v-for="[id, label, key] in g.items"
                            :key="id"
                            class="flex w-full items-center justify-between px-5 py-2 text-left text-sm hover:bg-muted"
                            :class="{ 'bg-muted font-medium': tab === id }"
                            @click="tab = id"
                        >
                            {{ label }}
                            <kbd
                                v-if="key"
                                class="rounded border px-1 font-mono text-[10px] text-muted-foreground"
                                >{{ key }}</kbd
                            >
                        </button>
                    </template>
                </nav>

                <div
                    class="max-h-[calc(85vh-5rem)] overflow-y-auto p-6 text-sm"
                >
                    <p
                        v-if="
                            !canManage &&
                            [
                                'agent',
                                'model',
                                'context',
                                'prompt',
                                'tools',
                                'cron',
                                'subagents',
                                'preferences',
                                'harness',
                                'commands',
                            ].includes(tab)
                        "
                        class="mb-4 rounded-md border p-3 text-muted-foreground"
                    >
                        Only a project owner can change these settings.
                    </p>
                    <p
                        v-if="Object.keys(errors).length"
                        class="mb-4 text-destructive"
                    >
                        {{ Object.values(errors)[0] }}
                    </p>

                    <!-- Agent: name and prompts -->
                    <form
                        v-if="tab === 'agent'"
                        class="space-y-3"
                        @submit.prevent="
                            saveAgent({
                                name: form.name,
                                lane: form.lane || null,
                                duty: form.duty,
                                context: { chat_lines: form.chatLines },
                            })
                        "
                    >
                        <label class="block"
                            >Name<input
                                v-model="form.name"
                                autocomplete="off"
                                class="mt-1 w-full rounded-md border bg-background px-2 py-1"
                        /></label>
                        <label class="block"
                            >Lane (the kind of work this agent owns. The lead
                            reads it to decide who gets what)
                            <textarea
                                v-model="form.lane"
                                rows="2"
                                maxlength="500"
                                class="mt-1 w-full rounded-md border bg-background px-2 py-1"
                            />
                        </label>
                        <label class="block"
                            >Duty in a coding pipeline (which step calls this
                            agent: plan, develop, test or review)
                            <select
                                v-model="form.duty"
                                class="mt-1 block rounded-md border bg-background px-2 py-1"
                            >
                                <option value="none">None</option>
                                <option value="planner">Planner</option>
                                <option value="developer">Developer</option>
                                <option value="tester">Tester</option>
                                <option value="reviewer">Reviewer</option>
                            </select>
                        </label>
                        <label class="block"
                            >Chat: lines shown per message (longer messages get
                            a "Show all" button, here and in team conversations)
                            <select
                                v-model.number="form.chatLines"
                                class="mt-1 block rounded-md border bg-background px-2 py-1"
                                data-testid="chat-lines"
                            >
                                <option :value="0">All lines</option>
                                <option
                                    v-for="n in [3, 6, 12, 24, 48]"
                                    :key="n"
                                    :value="n"
                                >
                                    {{ n }} lines
                                </option>
                            </select>
                        </label>
                        <Button type="submit" :disabled="!canManage"
                            >Save</Button
                        >
                        <p class="text-xs text-muted-foreground">
                            The agent's prompt is in
                            <button
                                type="button"
                                class="underline"
                                @click="tab = 'prompt'"
                            >
                                Prompt</button
                            >, and what runs it is in
                            <button
                                type="button"
                                class="underline"
                                @click="tab = 'model'"
                            >
                                Model</button
                            >.
                        </p>
                    </form>

                    <!-- Prompt -->
                    <div v-else-if="tab === 'prompt'" class="space-y-3">
                        <div class="flex items-start justify-between gap-3">
                            <p class="text-muted-foreground">
                                About {{ shortCount(promptTokens) }} tokens
                                across {{ (prompt ?? []).length }} section{{
                                    (prompt ?? []).length === 1 ? '' : 's'
                                }}, in the order the agent is given them. The
                                system prompt is yours. The rest is built by the
                                factory on every turn.
                            </p>
                            <div
                                class="flex shrink-0 overflow-hidden rounded-md border"
                                role="group"
                                aria-label="How to show the system prompt"
                            >
                                <button
                                    type="button"
                                    :aria-pressed="promptView === 'rendered'"
                                    class="px-2.5 py-1 text-xs"
                                    :class="
                                        promptView === 'rendered'
                                            ? 'bg-muted text-foreground'
                                            : 'text-muted-foreground'
                                    "
                                    @click="promptView = 'rendered'"
                                >
                                    Rendered
                                </button>
                                <button
                                    type="button"
                                    :aria-pressed="promptView === 'edit'"
                                    class="border-l px-2.5 py-1 text-xs"
                                    :class="
                                        promptView === 'edit'
                                            ? 'bg-muted text-foreground'
                                            : 'text-muted-foreground'
                                    "
                                    @click="promptView = 'edit'"
                                >
                                    Edit
                                </button>
                            </div>
                        </div>
                        <section
                            v-for="section in prompt ?? []"
                            :key="section.key"
                            class="rounded-md border"
                            :data-testid="`prompt-${section.key}`"
                        >
                            <header
                                class="flex items-center justify-between gap-3 border-b px-3 py-2"
                            >
                                <span class="flex min-w-0 items-center gap-2">
                                    <span
                                        class="rounded border px-1.5 py-0.5 text-[11px]"
                                        :class="
                                            section.key === 'custom'
                                                ? 'border-primary text-primary'
                                                : 'text-muted-foreground'
                                        "
                                        >{{
                                            section.key === 'custom'
                                                ? 'Custom'
                                                : 'Factory'
                                        }}</span
                                    >
                                    <span class="font-medium">{{
                                        section.title
                                    }}</span>
                                    <span
                                        class="truncate text-xs text-muted-foreground"
                                        >{{ section.source }}</span
                                    >
                                </span>
                                <span
                                    class="shrink-0 font-mono text-xs text-muted-foreground"
                                    >{{ section.tokens }} tokens</span
                                >
                            </header>
                            <form
                                v-if="
                                    section.key === 'custom' &&
                                    promptView === 'edit'
                                "
                                class="space-y-2 p-3"
                                @submit.prevent="
                                    saveAgent({
                                        instructions: form.instructions,
                                        reason: promptReason || null,
                                    });
                                    promptReason = '';
                                "
                            >
                                <textarea
                                    v-model="form.instructions"
                                    rows="16"
                                    class="w-full rounded-md border bg-background px-2 py-1 font-mono text-xs"
                                    aria-label="System prompt"
                                />
                                <input
                                    v-model="promptReason"
                                    maxlength="500"
                                    placeholder="Why the change (optional, kept in the change log)"
                                    aria-label="Why the change"
                                    class="w-full rounded-md border bg-background px-2 py-1"
                                />
                                <Button
                                    type="submit"
                                    size="sm"
                                    :disabled="!canManage"
                                    >Save</Button
                                >
                            </form>
                            <p
                                v-else-if="!section.text"
                                class="p-3 text-muted-foreground"
                            >
                                Empty. Switch to Edit to write the agent's
                                mission, instructions and boundaries.
                            </p>
                            <MarkdownContent
                                v-else
                                :source="section.text"
                                class="max-h-80 overflow-y-auto p-3 text-sm"
                            />
                        </section>
                    </div>

                    <!-- Commands -->
                    <form
                        v-else-if="tab === 'commands'"
                        class="space-y-3"
                        data-testid="commands-tab"
                        @submit.prevent="saveCommands"
                    >
                        <p class="text-muted-foreground">
                            Commands for this project that agents with the
                            coding tools can run with
                            <code>run_check</code>, without asking each time.
                            They run in the factory's own working copy, never in
                            your folder, with none of the server's environment.
                        </p>
                        <p
                            class="rounded-md border border-amber-500/50 p-3 text-xs text-amber-700 dark:text-amber-400"
                        >
                            A command runs the code in the working copy,
                            including what an agent wrote there. Set these only
                            for a project you trust. Any other command still
                            needs your approval each time.
                        </p>
                        <label class="block"
                            >Setup (once per working copy, installs what the
                            project needs)
                            <input
                                v-model="commandsForm.setup"
                                type="text"
                                maxlength="500"
                                :disabled="!canManage"
                                placeholder="composer install --no-interaction --prefer-dist --no-progress && cp .env.example .env && php artisan key:generate"
                                class="mt-1 w-full rounded-md border bg-background px-2 py-1 font-mono text-xs"
                                aria-label="Setup command"
                            />
                        </label>
                        <label class="block"
                            >Test (runs the project's tests)
                            <input
                                v-model="commandsForm.test"
                                type="text"
                                maxlength="500"
                                :disabled="!canManage"
                                placeholder="php -d memory_limit=-1 vendor/bin/pest --compact"
                                class="mt-1 w-full rounded-md border bg-background px-2 py-1 font-mono text-xs"
                                aria-label="Test command"
                            />
                        </label>
                        <p v-if="err('commands')" class="text-destructive">
                            {{ err('commands') }}
                        </p>
                        <Button type="submit" :disabled="!canManage"
                            >Save</Button
                        >
                    </form>

                    <!-- Harness -->
                    <div
                        v-else-if="tab === 'harness'"
                        class="space-y-3"
                        data-testid="harness-tab"
                    >
                        <p class="text-muted-foreground">
                            The bundles of tools this agent has. A harness
                            switches all of its tools on or off together. Pick
                            single tools in Tools. It applies from the agent's
                            next request.
                        </p>
                        <input
                            v-model="harnessSearch"
                            type="search"
                            placeholder="Search harnesses and tools"
                            class="w-full rounded-md border bg-background px-2 py-1"
                            aria-label="Search harnesses"
                            data-testid="harness-search"
                        />
                        <p
                            v-if="harnesses.length && !shownHarnesses.length"
                            class="text-muted-foreground"
                        >
                            No harnesses match "{{ harnessSearch }}".
                        </p>
                        <p
                            v-if="!harnesses.length"
                            class="text-muted-foreground"
                        >
                            No tools are registered.
                        </p>
                        <section
                            v-if="coreHarness && !harnessSearch.trim()"
                            class="rounded-md border p-3"
                            data-testid="harness-core"
                        >
                            <div
                                class="flex items-center justify-between gap-2"
                            >
                                <h3 class="font-medium">
                                    {{ coreHarness[0] }}
                                    <code
                                        class="ml-1 rounded border px-1 text-[11px] font-normal text-muted-foreground"
                                        >{{ coreHarness[1].key }}</code
                                    >
                                </h3>
                                <span
                                    class="text-xs text-muted-foreground"
                                    title="Always on"
                                    >🔒</span
                                >
                            </div>
                            <p class="mt-1 text-xs text-muted-foreground">
                                {{ coreHarness[1].about }}
                            </p>
                        </section>
                        <section
                            v-for="h in shownHarnesses"
                            :key="h.group"
                            class="rounded-md border p-3"
                            :class="{ 'opacity-60': !h.on }"
                            :data-testid="`harness-${h.group}`"
                        >
                            <div
                                class="flex items-center justify-between gap-2"
                            >
                                <h3 class="font-medium">
                                    {{ h.group }}
                                    <code
                                        v-if="h.key"
                                        class="ml-1 rounded border px-1 text-[11px] font-normal text-muted-foreground"
                                        >{{ h.key }}</code
                                    >
                                    <span
                                        class="ml-1 text-xs font-normal text-muted-foreground"
                                        >{{ h.on }}/{{
                                            h.tools.length
                                        }}
                                        on</span
                                    >
                                </h3>
                                <button
                                    type="button"
                                    role="switch"
                                    :aria-checked="h.on === h.tools.length"
                                    :aria-label="`${h.group} harness enabled`"
                                    :disabled="!canManage"
                                    class="relative h-5 w-[34px] shrink-0 rounded-full transition-colors disabled:cursor-not-allowed"
                                    :class="h.on ? 'bg-primary' : 'bg-muted'"
                                    @click="toggleHarness(h.group, !h.on)"
                                >
                                    <span
                                        class="absolute top-0.5 left-0.5 size-4 rounded-full bg-background transition-transform"
                                        :class="h.on ? 'translate-x-3.5' : ''"
                                    />
                                </button>
                            </div>
                            <p
                                v-if="h.about"
                                class="mt-1 text-xs text-muted-foreground"
                            >
                                {{ h.about }}
                            </p>
                            <div class="mt-2 flex flex-wrap gap-1">
                                <span
                                    v-for="t in h.tools"
                                    :key="t.id"
                                    class="rounded border px-1.5 py-0.5 font-mono text-[11px]"
                                    :class="
                                        t.enabled
                                            ? 'text-primary'
                                            : 'text-muted-foreground'
                                    "
                                    >{{ t.name }}</span
                                >
                            </div>
                        </section>
                    </div>

                    <!-- Model -->
                    <form
                        v-else-if="tab === 'model'"
                        class="space-y-3"
                        @submit.prevent="
                            saveAgent({
                                runtime: form.runtime,
                                provider: form.provider || null,
                                model: form.model || null,
                                reasoning: form.reasoning || null,
                            })
                        "
                    >
                        <label class="block"
                            >Runtime (what runs this agent)
                            <select
                                v-model="form.runtime"
                                class="mt-1 w-full rounded-md border bg-background px-2 py-1"
                                aria-label="Runtime"
                                @change="form.model = ''"
                            >
                                <option value="laravel-ai">
                                    Factory agent (API keys and local models)
                                </option>
                                <option value="codex-cli">
                                    Codex CLI (signed-in ChatGPT account)
                                </option>
                                <option value="claude-cli">
                                    Claude CLI (signed-in Claude account)
                                </option>
                            </select>
                        </label>
                        <p
                            v-if="form.runtime !== settings?.agent?.runtime"
                            class="text-xs text-amber-700 dark:text-amber-400"
                        >
                            Not saved yet. Pick a model for this runtime and
                            press Save.
                        </p>
                        <p class="text-muted-foreground">
                            The runtime is the program that runs this agent's
                            turns: it sends the prompt, runs the tool loop and
                            keeps the memory.
                        </p>
                        <dl
                            class="grid grid-cols-[9rem_1fr] gap-y-1 rounded-md border p-3"
                        >
                            <dt class="text-muted-foreground">Tools</dt>
                            <dd>
                                {{
                                    form.runtime === 'laravel-ai'
                                        ? 'The factory tools switched on in Tools, checked by the server on every call'
                                        : form.runtime === 'claude-cli'
                                          ? "The CLI's own tools for reading files, plus the factory tools switched on in Tools, checked by the server on every call"
                                          : "The CLI's own read-only tools. The factory tools and the team tools are not available on Codex"
                                }}
                            </dd>
                            <dt class="text-muted-foreground">Memory</dt>
                            <dd>
                                {{
                                    form.runtime === 'laravel-ai'
                                        ? 'Kept by the factory, and summarized when the window fills (Context)'
                                        : 'Kept by the CLI in its own session'
                                }}
                            </dd>
                            <dt class="text-muted-foreground">Model</dt>
                            <dd>
                                {{
                                    form.runtime === 'laravel-ai'
                                        ? 'Any configured provider, picked in Model'
                                        : 'The models your signed-in account offers, picked in Model'
                                }}
                            </dd>
                        </dl>

                        <template v-if="form.runtime === 'laravel-ai'">
                            <p class="text-muted-foreground">
                                Leave a choice on Default to use the factory
                                default ({{
                                    settings?.agent?.defaults.provider
                                }}
                                {{ settings?.agent?.defaults.model }}). Hosted
                                Ollama models (names with "cloud") are not
                                listed.
                            </p>
                            <p
                                v-if="
                                    selectedModel?.tools === false ||
                                    (!form.model && defaultNoTools)
                                "
                                class="rounded-md border border-amber-500/50 p-3 text-amber-700 dark:text-amber-400"
                            >
                                This model cannot call tools. The agent will
                                answer without its tools.
                            </p>

                            <label class="block"
                                >Provider
                                <select
                                    v-model="form.provider"
                                    class="mt-1 w-full rounded-md border bg-background px-2 py-1"
                                    @change="form.model = ''"
                                >
                                    <option value="">
                                        Default ({{
                                            settings?.agent?.defaults.provider
                                        }})
                                    </option>
                                    <option
                                        v-for="p in configuredProviders"
                                        :key="p.name"
                                        :value="p.name"
                                    >
                                        {{ p.name
                                        }}{{ p.local ? ' (local)' : '' }}
                                    </option>
                                </select>
                            </label>

                            <div class="block">
                                <div class="flex items-center justify-between">
                                    <label for="factory-model">Model</label>
                                    <button
                                        type="button"
                                        class="text-xs underline"
                                        :disabled="loadingModels"
                                        @click="loadModels(true)"
                                    >
                                        {{
                                            loadingModels
                                                ? 'Loading…'
                                                : 'Reload list'
                                        }}
                                    </button>
                                </div>
                                <input
                                    v-if="modelOptions.length > 12"
                                    v-model="modelFilter"
                                    class="mt-1 w-full rounded-md border bg-background px-2 py-1"
                                    placeholder="Filter models"
                                    aria-label="Filter models"
                                />
                                <select
                                    id="factory-model"
                                    v-model="form.model"
                                    class="mt-1 w-full rounded-md border bg-background px-2 py-1"
                                >
                                    <option value="">
                                        Default{{
                                            settings?.agent?.defaults.model &&
                                            !form.provider
                                                ? ` (${settings.agent.defaults.model})`
                                                : ''
                                        }}
                                    </option>
                                    <option
                                        v-for="m in visibleModels"
                                        :key="m.id"
                                        :value="m.id"
                                    >
                                        {{ m.id
                                        }}{{ m.vision ? ' · vision' : ''
                                        }}{{
                                            m.tools === false
                                                ? ' · no tools'
                                                : ''
                                        }}{{ m.loaded ? ' · loaded' : '' }}
                                    </option>
                                </select>
                                <div v-if="polling && pickedLoad" class="mt-2">
                                    <ModelLoadBar
                                        :load="pickedLoad"
                                        :offset="pickedOffset"
                                    />
                                </div>
                                <div
                                    v-else-if="canLoad"
                                    class="mt-2 flex items-center gap-2 text-xs text-muted-foreground"
                                >
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        @click="startLoad"
                                        >Load now</Button
                                    >
                                    <span class="text-muted-foreground"
                                        >Loads it into memory now, so the first
                                        message does not wait.</span
                                    >
                                </div>
                                <p
                                    v-if="
                                        !loadingModels && !modelOptions.length
                                    "
                                    class="mt-1 text-xs text-muted-foreground"
                                >
                                    No models were listed for this provider.
                                    Check that it is running or that its key is
                                    set, then reload.
                                </p>
                            </div>
                        </template>
                        <template v-else>
                            <p
                                v-if="form.runtime === 'claude-cli'"
                                class="rounded-md border p-3 text-muted-foreground"
                                data-testid="runtime-note"
                            >
                                This runs the Claude CLI as the server user. Its
                                own file tools only read, on a copy of the
                                project. It also gets the
                                {{ cliToolCount }} factory tool{{
                                    cliToolCount === 1 ? '' : 's'
                                }}
                                switched on in
                                <button
                                    type="button"
                                    class="underline"
                                    @click="tab = 'tools'"
                                >
                                    Tools</button
                                >, checked by the server on every call. Its
                                usage is counted by your Claude account, not
                                here.
                            </p>
                            <p
                                v-else
                                class="rounded-md border border-amber-500/50 p-3 text-amber-700 dark:text-amber-400"
                                data-testid="runtime-note"
                            >
                                This runs the Codex CLI as the server user,
                                read-only on a copy of the project. The
                                factory's tools, the team tools and subagents
                                are not available on Codex, and its usage is
                                counted by your ChatGPT account, not here.
                            </p>
                            <div
                                v-if="checkingRuntime && !runtimeStatus"
                                class="text-xs text-muted-foreground"
                            >
                                Checking sign-in…
                            </div>
                            <div
                                v-else-if="runtimeStatus?.signed_in"
                                class="rounded-md border p-3 text-xs"
                            >
                                Signed in on the server.
                                <button
                                    type="button"
                                    class="underline"
                                    :disabled="checkingRuntime"
                                    @click="checkRuntime(true)"
                                >
                                    {{
                                        checkingRuntime
                                            ? 'Checking…'
                                            : 'Check again'
                                    }}
                                </button>
                            </div>
                            <div
                                v-else-if="runtimeStatus"
                                :aria-busy="checkingRuntime"
                                :class="checkingRuntime && 'opacity-60'"
                                class="space-y-2 rounded-md border border-red-500/50 p-3 text-xs text-red-700 dark:text-red-400"
                            >
                                <p class="font-medium">
                                    Not signed in, or the CLI was not found on
                                    the server.
                                </p>
                                <ol class="list-decimal space-y-1 pl-4">
                                    <li>
                                        Open a terminal on the machine that runs
                                        the queue worker, as the same user that
                                        runs it.
                                    </li>
                                    <li>
                                        Run
                                        <code
                                            class="rounded bg-muted px-1 py-0.5"
                                            >{{ runtimeStatus.command }}</code
                                        >
                                        and finish the sign-in in the browser.
                                    </li>
                                    <li>
                                        Come back here and
                                        <button
                                            type="button"
                                            class="underline"
                                            :disabled="checkingRuntime"
                                            @click="checkRuntime(true)"
                                        >
                                            {{
                                                checkingRuntime
                                                    ? 'checking…'
                                                    : 'check again'
                                            }}</button
                                        >. No restart is needed.
                                    </li>
                                </ol>
                                <p class="text-muted-foreground">
                                    If the command is not found, install the CLI
                                    first, or set its full path in
                                    FACTORY_CODEX_BINARY or
                                    FACTORY_CLAUDE_BINARY.
                                </p>
                            </div>
                            <label
                                v-if="runtimeStatus?.models.length"
                                class="block"
                                >Model
                                <select
                                    v-model="form.model"
                                    class="mt-1 w-full rounded-md border bg-background px-2 py-1"
                                >
                                    <option value="">
                                        Default (the CLI's own)
                                    </option>
                                    <option
                                        v-for="m in runtimeStatus.models"
                                        :key="m.id"
                                        :value="m.id"
                                    >
                                        {{ m.label
                                        }}{{
                                            m.label === m.id ? '' : ` (${m.id})`
                                        }}
                                    </option>
                                </select>
                            </label>
                            <label v-else class="block"
                                >Model
                                <input
                                    v-model="form.model"
                                    class="mt-1 w-full rounded-md border bg-background px-2 py-1"
                                    placeholder="Leave empty for the CLI's own default"
                                />
                                <span
                                    class="mt-1 block text-xs text-muted-foreground"
                                    >The CLI did not list its models, so type
                                    one or leave this empty.</span
                                >
                            </label>
                        </template>

                        <label
                            v-if="form.runtime === 'laravel-ai'"
                            class="block"
                            >Reasoning
                            <select
                                v-model="form.reasoning"
                                class="mt-1 w-full rounded-md border bg-background px-2 py-1"
                            >
                                <option value="">Default</option>
                                <option value="low">Low</option>
                                <option value="medium">Medium</option>
                                <option value="high">High</option>
                            </select>
                        </label>
                        <Button type="submit" :disabled="!canManage"
                            >Save</Button
                        >
                    </form>

                    <!-- Context -->
                    <div v-else-if="tab === 'context'" class="space-y-4">
                        <p class="text-muted-foreground">
                            What the agent holds in mind: its
                            {{ shortCount(Number(form.window)) }} token window,
                            and when it summarizes to make room.
                        </p>
                        <section class="space-y-3 rounded-md border p-4">
                            <h3 class="font-medium">Context window</h3>
                            <ContextMarkers
                                v-model:compact="form.compact"
                                v-model:force="form.force"
                                :window="Number(form.window)"
                                :used="contextTokens ?? null"
                                :disabled="!canManage"
                                @commit="saveMarkers"
                            />
                            <p class="text-xs text-muted-foreground">
                                At the accent marker a summary is written in the
                                background after an answer, while you keep
                                working. At the second marker the next request
                                waits for it. Drag either marker, or focus one
                                and use the arrow keys. The fill is the open
                                conversation, estimated from its length.
                            </p>
                            <form
                                class="flex flex-wrap items-end gap-3"
                                @submit.prevent="
                                    saveAgent({
                                        context: {
                                            window: Number(form.window),
                                            bar: form.bar,
                                        },
                                    })
                                "
                            >
                                <label class="block"
                                    >Window (tokens)<input
                                        v-model="form.window"
                                        type="number"
                                        min="1024"
                                        class="mt-1 block w-36 rounded-md border bg-background px-2 py-1"
                                /></label>
                                <label class="block"
                                    >Show the bar
                                    <select
                                        v-model="form.bar"
                                        class="mt-1 block rounded-md border bg-background px-2 py-1"
                                    >
                                        <option value="inline">Inline</option>
                                        <option value="full">Full width</option>
                                        <option value="hidden">Hidden</option>
                                    </select>
                                </label>
                                <Button
                                    type="submit"
                                    size="sm"
                                    :disabled="!canManage"
                                    >Save</Button
                                >
                            </form>
                            <p
                                v-if="
                                    err('context.force_at_pct') ||
                                    err('context')
                                "
                                class="text-destructive"
                            >
                                {{
                                    err('context.force_at_pct') ||
                                    err('context')
                                }}
                            </p>
                        </section>
                        <section class="space-y-3 rounded-md border p-4">
                            <div
                                class="flex items-center justify-between gap-3"
                            >
                                <h3 class="font-medium">Compaction</h3>
                                <button
                                    type="button"
                                    role="switch"
                                    :aria-checked="form.compaction"
                                    aria-label="Automatic compaction"
                                    :disabled="
                                        !canManage ||
                                        form.runtime !== 'laravel-ai'
                                    "
                                    class="relative h-5 w-[34px] shrink-0 rounded-full transition-colors disabled:cursor-not-allowed disabled:opacity-50"
                                    :class="
                                        form.compaction &&
                                        form.runtime === 'laravel-ai'
                                            ? 'bg-primary'
                                            : 'bg-muted-foreground/40'
                                    "
                                    data-testid="compaction-switch"
                                    @click="toggleCompaction"
                                >
                                    <span
                                        class="absolute top-0.5 left-0.5 size-4 rounded-full bg-background transition-transform"
                                        :class="
                                            form.compaction &&
                                            form.runtime === 'laravel-ai'
                                                ? 'translate-x-3.5'
                                                : ''
                                        "
                                    />
                                </button>
                            </div>
                            <p class="text-muted-foreground">
                                <template v-if="form.runtime !== 'laravel-ai'"
                                    >This agent runs on a CLI, which keeps its
                                    own memory, so the factory does not compact
                                    it.</template
                                >
                                <template v-else
                                    >Automatic compaction is
                                    {{ form.compaction ? 'on' : 'off' }}.
                                    Summarized messages stay in the conversation
                                    for you to read. The agent is given the
                                    summary in their place.</template
                                >
                            </p>
                            <div class="flex flex-wrap gap-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    :disabled="
                                        !conversationId ||
                                        compacting ||
                                        form.runtime !== 'laravel-ai'
                                    "
                                    :title="
                                        conversationId
                                            ? 'Summarize the older messages of the open conversation now'
                                            : 'Open a conversation on the factory page first'
                                    "
                                    @click="compactNow"
                                    >{{
                                        compacting
                                            ? 'Summarizing…'
                                            : 'Compact now'
                                    }}</Button
                                >
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    :disabled="!base"
                                    title="Start a new conversation, so the agent begins with an empty context"
                                    @click="newContext"
                                    >New context</Button
                                >
                            </div>
                        </section>
                    </div>

                    <!-- Tools -->
                    <div v-else-if="tab === 'tools'" class="space-y-3">
                        <p
                            v-if="
                                settings?.agent &&
                                !settings.agent.tools_supported
                            "
                            class="rounded-md border border-amber-500/50 p-3 text-amber-700 dark:text-amber-400"
                        >
                            The current model cannot call tools, so the agent
                            answers without them. Pick a model that supports
                            tools in the Model tab.
                        </p>
                        <p class="text-muted-foreground">
                            Every tool the agent can call, grouped by what it
                            works on. Turn any tool off with one click. It
                            applies from the agent's next request, and the
                            server blocks a disabled tool.
                        </p>
                        <div class="flex items-center gap-2">
                            <input
                                v-model="toolSearch"
                                type="search"
                                placeholder="Search tools"
                                class="min-w-0 flex-1 rounded-md border bg-background px-2 py-1"
                                aria-label="Search tools"
                            />
                            <div
                                class="flex shrink-0 overflow-hidden rounded-md border"
                                role="group"
                                aria-label="How much to show"
                            >
                                <button
                                    v-for="[v, label] in toolViews"
                                    :key="v"
                                    type="button"
                                    :aria-pressed="toolView === v"
                                    class="px-2.5 py-1 text-xs not-first:border-l"
                                    :class="
                                        toolView === v
                                            ? 'bg-muted text-foreground'
                                            : 'text-muted-foreground'
                                    "
                                    @click="toolView = v"
                                >
                                    {{ label }}
                                </button>
                            </div>
                        </div>
                        <p
                            v-if="!settings?.tools.length"
                            class="text-muted-foreground"
                        >
                            No tools are registered.
                        </p>
                        <p
                            v-else-if="!toolGroups.length"
                            class="text-muted-foreground"
                        >
                            No tools match "{{ toolSearch }}".
                        </p>
                        <section v-for="g in toolGroups" :key="g.group">
                            <h3
                                class="mt-4 mb-2 text-[11px] font-medium tracking-wider text-muted-foreground uppercase"
                            >
                                {{ g.group }}
                                <span class="ml-1 tracking-normal normal-case"
                                    >{{ g.on }}/{{ g.tools.length }} on</span
                                >
                            </h3>
                            <div
                                class="grid gap-2"
                                :class="
                                    toolView === 'title'
                                        ? 'grid-cols-[repeat(auto-fill,minmax(190px,1fr))]'
                                        : 'grid-cols-[repeat(auto-fill,minmax(290px,1fr))]'
                                "
                            >
                                <div
                                    v-for="t in g.tools"
                                    :key="t.id"
                                    class="flex flex-col gap-1 rounded-md border p-2"
                                    :class="{ 'opacity-60': !t.enabled }"
                                >
                                    <div
                                        class="flex items-center justify-between gap-2"
                                    >
                                        <span
                                            class="truncate font-mono text-xs text-primary"
                                            >{{ t.name }}</span
                                        >
                                        <button
                                            type="button"
                                            role="switch"
                                            :aria-checked="t.enabled"
                                            :aria-label="`${t.name} enabled`"
                                            :disabled="!canManage"
                                            class="relative h-5 w-[34px] shrink-0 rounded-full transition-colors disabled:cursor-not-allowed"
                                            :class="
                                                t.enabled
                                                    ? 'bg-primary'
                                                    : 'bg-muted'
                                            "
                                            @click="
                                                toggleTool(t.id, !t.enabled)
                                            "
                                        >
                                            <span
                                                class="absolute top-0.5 left-0.5 size-4 rounded-full bg-background transition-transform"
                                                :class="
                                                    t.enabled
                                                        ? 'translate-x-3.5'
                                                        : ''
                                                "
                                            />
                                        </button>
                                    </div>
                                    <p
                                        v-if="toolView === 'description'"
                                        class="text-xs text-muted-foreground"
                                    >
                                        {{ t.description
                                        }}<span v-if="!t.approved">
                                            · not approved</span
                                        >
                                    </p>
                                    <div
                                        v-if="toolView === 'params'"
                                        class="font-mono text-[11px]"
                                    >
                                        <span
                                            v-if="!t.params.length"
                                            class="text-muted-foreground"
                                            >no arguments</span
                                        >
                                        <div
                                            v-for="p in t.params"
                                            :key="p.name"
                                        >
                                            {{ p.name
                                            }}{{ p.required ? '' : '?' }}:
                                            <span
                                                class="text-muted-foreground"
                                                >{{ p.type }}</span
                                            >
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </section>
                    </div>

                    <!-- Cron -->
                    <div v-else-if="tab === 'cron'" class="space-y-6">
                        <p class="text-muted-foreground">
                            Work on a schedule, in UTC. On every run the prompt
                            goes to the agent as a work item. The scheduler must
                            be running (<code>just schedule</code>).
                        </p>
                        <section class="space-y-3">
                            <div class="flex items-start justify-between gap-4">
                                <div>
                                    <h3
                                        class="flex items-center gap-1.5 font-medium"
                                    >
                                        <CalendarClock class="size-4" />
                                        Cron Prompts
                                    </h3>
                                    <p class="text-xs text-muted-foreground">
                                        Quick, free form agent work. On every
                                        run the prompt goes to the agent.
                                    </p>
                                </div>
                                <Button
                                    size="sm"
                                    :disabled="!canManage"
                                    data-testid="new-cron-prompt"
                                    @click="openCronForm()"
                                    ><Plus />New cron prompt</Button
                                >
                            </div>
                            <div
                                v-if="cronEditing === 'new'"
                                class="rounded-md border p-3"
                            >
                                <CronPromptForm
                                    v-model="cronForm"
                                    submit-label="Add"
                                    :disabled="!canManage"
                                    :error="err('schedule')"
                                    @submit="saveCron"
                                    @cancel="closeCronForm"
                                />
                            </div>
                            <p
                                v-if="
                                    !(cron ?? []).length &&
                                    cronEditing !== 'new'
                                "
                                class="py-2 text-muted-foreground"
                            >
                                No cron prompts yet. Create one here, or ask the
                                agent: "every weekday at 9:00, check the open
                                TODOs and keep a page of them".
                            </p>
                            <article
                                v-for="job in cron ?? []"
                                :key="job.id"
                                class="rounded-md border p-3"
                            >
                                <CronPromptForm
                                    v-if="cronEditing === job.id"
                                    v-model="cronForm"
                                    submit-label="Save"
                                    :disabled="!canManage"
                                    :error="err('schedule')"
                                    @submit="saveCron"
                                    @cancel="closeCronForm"
                                />
                                <template v-else>
                                    <div class="flex items-center gap-3">
                                        <button
                                            type="button"
                                            role="switch"
                                            :aria-checked="job.enabled"
                                            :aria-label="`${job.name} enabled`"
                                            :disabled="!canManage"
                                            class="relative h-5 w-[34px] shrink-0 rounded-full transition-colors disabled:cursor-not-allowed"
                                            :class="
                                                job.enabled
                                                    ? 'bg-primary'
                                                    : 'bg-muted-foreground/40'
                                            "
                                            @click="toggleCron(job)"
                                        >
                                            <span
                                                class="absolute top-0.5 left-0.5 size-4 rounded-full bg-background transition-transform"
                                                :class="
                                                    job.enabled
                                                        ? 'translate-x-3.5'
                                                        : ''
                                                "
                                            />
                                        </button>
                                        <span class="font-medium">{{
                                            job.name
                                        }}</span>
                                        <Badge
                                            v-if="describeCron(job.schedule)"
                                            variant="outline"
                                            >{{
                                                describeCron(job.schedule)
                                            }}</Badge
                                        >
                                        <span
                                            class="ml-auto text-xs text-muted-foreground"
                                            >{{
                                                job.enabled ? 'On' : 'Off'
                                            }}</span
                                        >
                                    </div>
                                    <p
                                        class="mt-2 whitespace-pre-line text-muted-foreground"
                                    >
                                        {{ job.prompt }}
                                    </p>
                                    <p
                                        class="mt-2 text-xs text-muted-foreground"
                                    >
                                        Cron
                                        <code class="font-mono">{{
                                            job.schedule
                                        }}</code>
                                        ·
                                        {{
                                            job.last_run_at
                                                ? `Last run ${atUtc(job.last_run_at)}`
                                                : 'Never run'
                                        }}<template v-if="job.next_run_at">
                                            · Next run
                                            {{
                                                new Date(job.next_run_at)
                                                    .toISOString()
                                                    .slice(0, 16)
                                                    .replace('T', ' ')
                                            }}
                                            UTC</template
                                        >
                                    </p>
                                    <div class="mt-2 flex gap-1">
                                        <Button
                                            size="sm"
                                            variant="secondary"
                                            @click="runCron(job)"
                                            ><Play />Run now</Button
                                        >
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            :disabled="!canManage"
                                            @click="openCronForm(job)"
                                            ><Pencil />Edit</Button
                                        >
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            :disabled="!canManage"
                                            @click="removeCron(job)"
                                            >Delete</Button
                                        >
                                    </div>
                                </template>
                            </article>
                        </section>
                    </div>

                    <!-- Subagents -->
                    <div v-else-if="tab === 'subagents'" class="space-y-3">
                        <p class="text-muted-foreground">
                            One-off agents the main agent starts for a single
                            task. Each runs with only the tools it was handed.
                            The tool call limit and time limit are checked at
                            every tool call, and a job that overruns its time is
                            cut off shortly after:
                            {{ subagentDefaults?.max_tool_calls ?? '?' }} tool
                            calls,
                            {{ subagentDefaults?.timeout_seconds ?? '?' }}
                            seconds,
                            {{ subagentDefaults?.max_concurrent ?? '?' }} at a
                            time. The limits are set on the server.
                        </p>
                        <p
                            v-if="!(subagents ?? []).length"
                            class="text-muted-foreground"
                        >
                            No subagent runs yet.
                        </p>
                        <article
                            v-for="run in subagents ?? []"
                            :key="run.id"
                            class="rounded-md border p-3"
                        >
                            <div
                                class="flex items-center justify-between gap-2"
                            >
                                <span class="font-medium"
                                    >Run {{ run.id }}
                                    <span class="text-xs text-muted-foreground"
                                        >by {{ run.spawned_by }}</span
                                    ></span
                                >
                                <span class="flex items-center gap-2">
                                    <Badge variant="secondary"
                                        >{{ run.status
                                        }}{{
                                            run.limit
                                                ? ` (${run.limit} limit)`
                                                : ''
                                        }}</Badge
                                    >
                                    <Button
                                        v-if="active(run)"
                                        size="sm"
                                        variant="outline"
                                        :disabled="!canManage"
                                        @click="cancelSubagent(run)"
                                        >Cancel</Button
                                    >
                                </span>
                            </div>
                            <p class="mt-1 whitespace-pre-wrap">
                                {{ run.prompt }}
                            </p>
                            <p class="mt-1 text-xs text-muted-foreground">
                                Tools:
                                {{
                                    run.tools.length
                                        ? run.tools.join(', ')
                                        : 'none'
                                }}
                                · {{ run.calls }} of
                                {{ run.max_tool_calls }} calls · started
                                {{ at(run.started_at) }}
                            </p>
                            <details v-if="run.tool_calls?.length" class="mt-2">
                                <summary
                                    class="cursor-pointer text-xs text-muted-foreground"
                                >
                                    Tool calls
                                </summary>
                                <div
                                    v-for="(call, i) in run.tool_calls"
                                    :key="i"
                                    class="mt-1 border-t pt-1 text-xs"
                                >
                                    <span class="font-medium">{{
                                        call.tool
                                    }}</span>
                                    · {{ call.status }} ·
                                    {{ call.duration_ms }} ms
                                    <pre
                                        v-if="call.input"
                                        class="whitespace-pre-wrap"
                                        >{{
                                            JSON.stringify(call.input, null, 2)
                                        }}</pre>
                                    <pre
                                        v-if="call.output"
                                        class="whitespace-pre-wrap"
                                        >{{
                                            JSON.stringify(call.output, null, 2)
                                        }}</pre>
                                    <p
                                        v-if="call.error"
                                        class="text-destructive"
                                    >
                                        {{ call.error }}
                                    </p>
                                </div>
                            </details>
                            <p
                                v-if="run.partial"
                                class="mt-2 text-xs text-muted-foreground"
                            >
                                Stopped early. This result is partial.
                            </p>
                            <pre
                                v-if="run.output"
                                class="mt-2 text-xs whitespace-pre-wrap"
                                >{{ run.output }}</pre>
                            <p v-if="run.error" class="mt-2 text-destructive">
                                {{ run.error }}
                            </p>
                        </article>
                        <p v-if="err('subagent')" class="text-destructive">
                            {{ err('subagent') }}
                        </p>
                    </div>

                    <!-- Approvals -->
                    <div v-else-if="tab === 'approvals'" class="space-y-3">
                        <DecisionCard
                            v-for="d in decisions ?? []"
                            :key="`decision-${d.id}`"
                            :base="base ?? ''"
                            :decision="d"
                            :can-manage="canManage"
                            @changed="emit('refresh')"
                        />
                        <p
                            v-if="
                                !(approvals ?? []).length &&
                                !(decisions ?? []).length
                            "
                            class="text-muted-foreground"
                        >
                            Nothing is waiting for you. Approvals appear when an
                            agent needs a go-ahead, and questions when it needs
                            your answer.
                        </p>
                        <article
                            v-for="a in approvals ?? []"
                            :key="a.id"
                            class="rounded-md border p-3"
                        >
                            <div class="flex items-center justify-between">
                                <span class="font-medium">{{
                                    a.summary ?? a.work_item
                                }}</span
                                ><Badge variant="secondary">{{
                                    a.status
                                }}</Badge>
                            </div>
                            <pre
                                v-if="a.action"
                                class="mt-2 text-xs whitespace-pre-wrap"
                                >{{ JSON.stringify(a.action, null, 2) }}</pre>
                            <div
                                v-if="a.status === 'pending' && canManage"
                                class="mt-2 flex gap-2"
                            >
                                <Button size="sm" @click="decide(a, 'approve')"
                                    >Approve</Button
                                >
                                <Button
                                    size="sm"
                                    variant="outline"
                                    @click="decide(a, 'deny')"
                                    >Deny</Button
                                >
                            </div>
                        </article>
                    </div>

                    <!-- Activity -->
                    <div v-else-if="tab === 'activity'" class="space-y-1">
                        <p
                            v-if="!(activity ?? []).length"
                            class="text-muted-foreground"
                        >
                            Nothing has happened yet.
                        </p>
                        <div
                            v-for="e in activity ?? []"
                            :key="e.id"
                            class="border-b py-2"
                        >
                            <div class="flex items-start gap-2">
                                <div class="min-w-0 flex-1">
                                    <div>{{ e.summary }}</div>
                                    <div class="text-xs text-muted-foreground">
                                        {{ e.actor }} · {{ e.kind }} ·
                                        {{ at(e.at) }}
                                    </div>
                                </div>
                                <Button
                                    v-if="e.undoable && canManage"
                                    size="sm"
                                    variant="outline"
                                    @click="undo(e)"
                                    >Undo</Button
                                >
                            </div>
                        </div>
                    </div>

                    <!-- Changes: the factory's change log -->
                    <div v-else-if="tab === 'changes'" class="space-y-2">
                        <p class="text-muted-foreground">
                            Changes to how this factory works, newest first:
                            prompts, tools, models, duties and checks.
                        </p>
                        <p
                            v-if="!(changes ?? []).length"
                            class="text-muted-foreground"
                        >
                            Nothing has changed yet.
                        </p>
                        <article
                            v-for="c in changes ?? []"
                            :key="c.id"
                            class="rounded-md border p-3"
                        >
                            <div
                                class="flex items-center justify-between gap-2"
                            >
                                <span class="font-medium"
                                    >{{ c.kind }} ·
                                    {{ c.subject_name ?? c.subject }}</span
                                >
                                <span class="text-xs text-muted-foreground"
                                    >{{ c.decided_by }} · {{ at(c.at) }}</span
                                >
                            </div>
                            <p v-if="c.reason" class="mt-1">{{ c.reason }}</p>
                            <div class="mt-2 grid grid-cols-2 gap-2 text-xs">
                                <pre
                                    class="max-h-48 overflow-auto rounded bg-red-500/10 p-2 whitespace-pre-wrap"
                                    >{{
                                        JSON.stringify(c.before, null, 2)
                                    }}</pre>
                                <pre
                                    class="max-h-48 overflow-auto rounded bg-green-500/10 p-2 whitespace-pre-wrap"
                                    >{{
                                        JSON.stringify(c.after, null, 2)
                                    }}</pre>
                            </div>
                        </article>
                    </div>

                    <!-- Blueprints: the meta-factory's list -->
                    <div
                        v-else-if="tab === 'blueprints' && meta"
                        class="space-y-4"
                    >
                        <p class="text-muted-foreground">
                            The templates new factories start from. The keeper
                            drafts versions; a person activates one. Running
                            factories move to a newer version only when you
                            upgrade them.
                        </p>
                        <article
                            v-for="b in meta.blueprints"
                            :key="b.key"
                            class="rounded-md border p-3"
                        >
                            <button
                                type="button"
                                class="flex w-full items-center justify-between gap-2 text-left"
                                @click="
                                    openBlueprint =
                                        openBlueprint === b.key ? null : b.key
                                "
                            >
                                <span class="font-medium"
                                    >{{ b.name }}
                                    <span class="text-muted-foreground"
                                        >· {{ b.key }}</span
                                    ></span
                                >
                                <Badge
                                    :variant="
                                        b.active ? 'secondary' : 'outline'
                                    "
                                    >{{
                                        b.active
                                            ? `v${b.active} active`
                                            : 'none active'
                                    }}</Badge
                                >
                            </button>
                            <p
                                v-if="b.description"
                                class="mt-1 text-muted-foreground"
                            >
                                {{ b.description }}
                            </p>
                            <div
                                v-if="openBlueprint === b.key"
                                class="mt-3 space-y-3"
                            >
                                <div
                                    v-for="v in b.versions"
                                    :key="v.version"
                                    class="rounded border p-2"
                                >
                                    <div
                                        class="flex flex-wrap items-center justify-between gap-2"
                                    >
                                        <span
                                            >v{{ v.version }}
                                            <Badge
                                                :variant="
                                                    v.status === 'active'
                                                        ? 'secondary'
                                                        : 'outline'
                                                "
                                                >{{ v.status }}</Badge
                                            >
                                            <span
                                                class="text-xs text-muted-foreground"
                                            >
                                                {{ v.created_by }} ·
                                                {{ at(v.at) }}
                                                <template v-if="v.cloned_from"
                                                    >· from
                                                    {{
                                                        v.cloned_from
                                                    }}</template
                                                ></span
                                            ></span
                                        >
                                        <span
                                            v-if="canManage"
                                            class="flex gap-2"
                                        >
                                            <Button
                                                v-if="v.status !== 'active'"
                                                size="sm"
                                                @click="
                                                    activateBlueprint(b.key, v)
                                                "
                                                >Activate</Button
                                            >
                                            <Button
                                                v-if="v.status !== 'retired'"
                                                size="sm"
                                                variant="outline"
                                                @click="
                                                    retireBlueprint(b.key, v)
                                                "
                                                >Retire</Button
                                            >
                                        </span>
                                    </div>
                                    <pre
                                        class="mt-2 max-h-48 overflow-auto rounded bg-muted p-2 text-xs whitespace-pre-wrap"
                                        >{{
                                            JSON.stringify(v.body, null, 2)
                                        }}</pre>
                                </div>
                                <p class="font-medium">Change log</p>
                                <div
                                    v-for="c in b.changes"
                                    :key="c.id"
                                    class="rounded border p-2"
                                >
                                    <div
                                        class="flex items-center justify-between gap-2"
                                    >
                                        <span
                                            >v{{ c.version }} ·
                                            {{ c.kind }}</span
                                        >
                                        <span
                                            class="text-xs text-muted-foreground"
                                            >{{ c.decided_by }} ·
                                            {{ at(c.at) }}</span
                                        >
                                    </div>
                                    <p v-if="c.reason" class="mt-1">
                                        {{ c.reason }}
                                    </p>
                                    <div
                                        v-if="c.before || c.after"
                                        class="mt-2 grid grid-cols-2 gap-2 text-xs"
                                    >
                                        <pre
                                            class="max-h-48 overflow-auto rounded bg-red-500/10 p-2 whitespace-pre-wrap"
                                            >{{
                                                JSON.stringify(
                                                    c.before,
                                                    null,
                                                    2,
                                                )
                                            }}</pre>
                                        <pre
                                            class="max-h-48 overflow-auto rounded bg-green-500/10 p-2 whitespace-pre-wrap"
                                            >{{
                                                JSON.stringify(c.after, null, 2)
                                            }}</pre>
                                    </div>
                                </div>
                            </div>
                        </article>

                        <label class="block space-y-1">
                            <span class="font-medium">Builder</span>
                            <span class="block text-xs text-muted-foreground"
                                >The dev-team factory on this server's own
                                repository that builds template changes: the
                                capabilities a blueprint needs that take
                                code.</span
                            >
                            <select
                                class="w-full rounded-md border bg-transparent px-2 py-1"
                                :value="meta.builder ?? ''"
                                :disabled="!canManage"
                                data-testid="builder-select"
                                @change="
                                    setBuilder(
                                        ($event.target as HTMLSelectElement)
                                            .value,
                                    )
                                "
                            >
                                <option value="">None</option>
                                <option
                                    v-for="f in meta.factories"
                                    :key="f.uuid"
                                    :value="f.uuid"
                                >
                                    {{ f.name }} · {{ f.project }}
                                </option>
                            </select>
                        </label>

                        <p class="font-medium">Factories</p>
                        <p
                            v-if="!meta.factories.length"
                            class="text-muted-foreground"
                        >
                            No other factory yet. Ask the keeper to spin one up.
                        </p>
                        <div
                            v-for="f in meta.factories"
                            :key="f.id"
                            class="flex flex-wrap items-center justify-between gap-2 rounded-md border p-3"
                        >
                            <span>
                                <a
                                    :href="`/factories/${f.uuid}`"
                                    class="font-medium underline-offset-2 hover:underline"
                                    >{{ f.name }}</a
                                >
                                <span class="text-muted-foreground">
                                    · {{ f.project }} ·
                                    {{
                                        f.blueprint
                                            ? `${f.blueprint.key} v${f.blueprint.version}`
                                            : 'no blueprint'
                                    }}
                                    ·
                                    {{
                                        f.owner
                                            ? `owner ${f.owner}`
                                            : 'no owner'
                                    }}
                                    · {{ f.stage }}
                                </span>
                            </span>
                            <span class="flex gap-2">
                                <Button
                                    v-if="canManage && f.newer_blueprint"
                                    size="sm"
                                    @click="upgradeFactory(f)"
                                    >Upgrade to v{{ f.newer_blueprint }}</Button
                                >
                                <Button
                                    v-if="canManage && f.stage !== 'retired'"
                                    size="sm"
                                    variant="outline"
                                    @click="retireFactory(f)"
                                    >Retire</Button
                                >
                            </span>
                        </div>
                    </div>

                    <div v-else-if="tab === 'traces'" class="space-y-3">
                        <p class="text-muted-foreground">
                            The agent's recent turns, newest first: the model
                            that answered, its tokens, and each tool it called.
                        </p>
                        <div class="flex items-center gap-2">
                            <input
                                v-model="traceSearch"
                                type="search"
                                aria-label="Search traces"
                                placeholder="Search conversation, model, tool or error"
                                class="min-w-0 flex-1 rounded-md border bg-background px-2 py-1 text-xs"
                            />
                            <select
                                v-model="traceFilter"
                                aria-label="Filter traces"
                                class="rounded-md border bg-background px-1.5 py-1 text-xs"
                            >
                                <option value="all">All turns</option>
                                <option value="tools">Used tools</option>
                                <option value="errors">Tool errors</option>
                                <option value="subagent">Subagent calls</option>
                            </select>
                            <select
                                v-model.number="traceWithin"
                                aria-label="Within the last"
                                class="rounded-md border bg-background px-1.5 py-1 text-xs"
                            >
                                <option :value="0">Any time</option>
                                <option :value="15">Last 15 min</option>
                                <option :value="60">Last hour</option>
                                <option :value="1440">Last 24 hours</option>
                                <option :value="10080">Last 7 days</option>
                            </select>
                        </div>
                        <p
                            v-if="!(traces ?? []).length"
                            class="text-muted-foreground"
                        >
                            No replies yet.
                        </p>
                        <p
                            v-else-if="!visibleTraces.length"
                            class="text-muted-foreground"
                        >
                            No turns match.
                        </p>
                        <div
                            v-for="turn in visibleTraces"
                            :key="turn.id"
                            class="rounded-md border p-3"
                        >
                            <div
                                class="flex items-baseline justify-between gap-2"
                            >
                                <span class="truncate font-medium">{{
                                    turn.conversation
                                }}</span>
                                <span
                                    class="shrink-0 text-xs text-muted-foreground"
                                    >{{ at(turn.at) }}</span
                                >
                            </div>
                            <div class="text-xs text-muted-foreground">
                                {{ turn.provider }} · {{ turn.model }} ·
                                {{ turn.input.toLocaleString() }} in ·
                                {{ turn.output.toLocaleString() }} out
                            </div>
                            <ul
                                v-if="turn.tools.length"
                                class="mt-2 space-y-1 text-xs"
                            >
                                <li
                                    v-for="(t, i) in turn.tools"
                                    :key="i"
                                    class="flex flex-wrap items-baseline gap-x-2"
                                >
                                    <span class="font-mono">{{ t.tool }}</span>
                                    <span
                                        :class="
                                            t.status === 'completed'
                                                ? 'text-muted-foreground'
                                                : 'text-destructive'
                                        "
                                        >{{ t.status }}</span
                                    >
                                    <span
                                        v-if="t.ms !== null"
                                        class="text-muted-foreground"
                                        >{{ t.ms }} ms</span
                                    >
                                    <span
                                        v-if="t.subagent"
                                        class="text-muted-foreground"
                                        >subagent</span
                                    >
                                    <span
                                        v-if="t.error"
                                        class="w-full truncate text-destructive"
                                        >{{ t.error }}</span
                                    >
                                </li>
                            </ul>
                            <p
                                v-else
                                class="mt-1 text-xs text-muted-foreground"
                            >
                                No tools called.
                            </p>
                        </div>
                    </div>

                    <div v-else-if="tab === 'usage'" class="space-y-3">
                        <div class="flex items-center justify-between">
                            <p class="text-muted-foreground">
                                Tokens used in this factory's conversations, by
                                provider and model.
                            </p>
                            <select
                                v-model="usageDays"
                                aria-label="Time range"
                                class="rounded-md border bg-background px-1.5 py-0.5 text-xs"
                            >
                                <option value="7">Last 7 days</option>
                                <option value="30">Last 30 days</option>
                            </select>
                        </div>
                        <p
                            v-if="!usageRows.length"
                            class="text-muted-foreground"
                        >
                            No replies in this time range.
                        </p>
                        <table v-else class="w-full text-left text-xs">
                            <thead class="text-muted-foreground">
                                <tr>
                                    <th class="py-1 font-medium">
                                        Provider · model
                                    </th>
                                    <th class="py-1 text-right font-medium">
                                        Replies
                                    </th>
                                    <th class="py-1 text-right font-medium">
                                        In
                                    </th>
                                    <th class="py-1 text-right font-medium">
                                        Cached
                                    </th>
                                    <th class="py-1 text-right font-medium">
                                        Out
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="r in usageRows"
                                    :key="r.provider + r.model"
                                    class="border-t"
                                >
                                    <td class="py-1.5">
                                        {{ r.provider }} · {{ r.model }}
                                    </td>
                                    <td class="py-1.5 text-right tabular-nums">
                                        {{ r.turns }}
                                    </td>
                                    <td class="py-1.5 text-right tabular-nums">
                                        {{ r.input.toLocaleString() }}
                                    </td>
                                    <td class="py-1.5 text-right tabular-nums">
                                        {{ r.cached.toLocaleString() }}
                                    </td>
                                    <td class="py-1.5 text-right tabular-nums">
                                        {{ r.output.toLocaleString() }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <p class="text-xs text-muted-foreground">
                            Counts only. For quota and cost, see the provider's
                            own dashboard. Replies from before this was recorded
                            are counted under the agent's current provider and
                            model.
                        </p>
                    </div>

                    <!-- Hotkeys -->
                    <!-- Jobs -->
                    <div v-else-if="tab === 'jobs'" class="space-y-3">
                        <template v-if="(agentJobs ?? []).length">
                            <p class="font-medium">
                                {{ settings?.agent?.name }}'s jobs
                            </p>
                            <p class="text-muted-foreground">
                                Prebuilt workflows of code plus agents that
                                belong to this agent.
                            </p>
                            <article
                                v-for="j in agentJobs"
                                :key="j.key"
                                class="rounded-md border p-3"
                                data-testid="agent-job"
                            >
                                <div
                                    class="flex flex-wrap items-center justify-between gap-2"
                                >
                                    <span class="flex items-center gap-2">
                                        <span class="font-medium">{{
                                            j.name
                                        }}</span>
                                        <code class="text-xs">{{ j.key }}</code>
                                        <Badge
                                            v-if="j.suggests"
                                            variant="outline"
                                            :title="j.suggests"
                                            >Suggests
                                            {{
                                                describeCron(j.suggests)
                                            }}</Badge
                                        >
                                    </span>
                                    <Button
                                        v-if="!j.tool && canManage"
                                        size="sm"
                                        @click="runAgentJob(j)"
                                        >Run now</Button
                                    >
                                    <span
                                        v-else-if="j.tool"
                                        class="text-xs text-muted-foreground"
                                        >Runs with
                                        <code>{{ j.tool }}</code></span
                                    >
                                </div>
                                <p class="mt-1 text-muted-foreground">
                                    {{ j.description }}
                                </p>
                                <p class="mt-1 text-xs text-muted-foreground">
                                    {{
                                        j.free
                                            ? 'Code only, so a run is free.'
                                            : 'A step costs model use.'
                                    }}
                                    <template v-if="j.last">
                                        Last: {{ j.last.summary }} ({{
                                            ago(j.last.at)
                                        }})</template
                                    >
                                </p>
                            </article>
                            <p class="pt-2 font-medium">Runs</p>
                        </template>
                        <p class="text-muted-foreground">
                            The newest runs: scheduled jobs that fired, and work
                            items someone ran. Open one to read what it did.
                        </p>
                        <p
                            v-if="!(jobs ?? []).length"
                            class="text-muted-foreground"
                        >
                            No runs yet.
                        </p>
                        <ul v-else class="divide-y rounded-md border">
                            <li v-for="job in jobs" :key="job.id">
                                <button
                                    type="button"
                                    class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left hover:bg-muted"
                                    @click="openJob(job)"
                                >
                                    <span class="min-w-0">
                                        <span class="block truncate">{{
                                            job.title ?? `Run ${job.id}`
                                        }}</span>
                                        <span
                                            class="block truncate text-xs"
                                            :class="
                                                job.error
                                                    ? 'text-destructive'
                                                    : 'text-muted-foreground'
                                            "
                                            >{{
                                                job.error ??
                                                `${job.scheduled ? 'Scheduled' : 'Started by a person'}${job.agent ? ` · ${job.agent}` : ''}${jobTime(job) ? ` · ${jobTime(job)}` : ''}`
                                            }}</span
                                        >
                                    </span>
                                    <span
                                        class="flex shrink-0 items-center gap-2 text-xs text-muted-foreground"
                                    >
                                        <Badge variant="secondary">{{
                                            job.status
                                        }}</Badge>
                                        <span v-if="job.started_at">{{
                                            ago(job.started_at)
                                        }}</span>
                                    </span>
                                </button>
                            </li>
                        </ul>
                    </div>

                    <!-- Team: collaboration, conversations, conversation prompt -->
                    <TeamSettings
                        v-else-if="
                            base &&
                            (tab === 'collaboration' ||
                                tab === 'conversations' ||
                                tab === 'convo')
                        "
                        :base="base"
                        :tab="tab"
                        :can-manage="canManage"
                        :collaboration="collaboration"
                        :rooms="rooms"
                        :conversation-prompt="conversationPrompt"
                        @refresh="emit('refresh')"
                        @close="open = false"
                    />

                    <!-- Preferences -->
                    <div v-else-if="tab === 'preferences'" class="space-y-3">
                        <p class="text-muted-foreground">
                            How you like things done here, in short plain
                            sentences. Every agent of this factory is told them
                            on every turn, and an agent can write one down when
                            you say "always" or "from now on".
                        </p>
                        <form
                            class="flex gap-2"
                            @submit.prevent="addPreference"
                        >
                            <input
                                v-model="preferenceText"
                                maxlength="500"
                                placeholder="Such as: keep pages short, with a summary first"
                                class="min-w-0 flex-1 rounded-md border bg-background px-2 py-1"
                                aria-label="New preference"
                                :disabled="!canManage"
                            />
                            <Button
                                type="submit"
                                size="sm"
                                :disabled="!canManage || !preferenceText.trim()"
                                >Add</Button
                            >
                        </form>
                        <p v-if="err('preference')" class="text-destructive">
                            {{ err('preference') }}
                        </p>
                        <p
                            v-if="!(preferences ?? []).length"
                            class="text-muted-foreground"
                        >
                            None written down yet.
                        </p>
                        <ul v-else class="divide-y rounded-md border">
                            <li
                                v-for="p in preferences"
                                :key="p.id"
                                class="flex items-center justify-between gap-3 px-3 py-2"
                            >
                                <form
                                    v-if="editingPreference?.id === p.id"
                                    class="flex min-w-0 flex-1 gap-2"
                                    @submit.prevent="savePreference"
                                >
                                    <input
                                        v-model="editingPreference.text"
                                        maxlength="500"
                                        class="min-w-0 flex-1 rounded-md border bg-background px-2 py-1"
                                        aria-label="Preference"
                                    />
                                    <Button type="submit" size="sm"
                                        >Save</Button
                                    >
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="ghost"
                                        @click="editingPreference = null"
                                        >Cancel</Button
                                    >
                                </form>
                                <template v-else>
                                    <span class="min-w-0"
                                        ><span class="block">{{ p.text }}</span
                                        ><span
                                            class="text-xs text-muted-foreground"
                                            >written down by {{ p.by }}</span
                                        ></span
                                    >
                                    <span
                                        v-if="canManage"
                                        class="flex shrink-0 gap-1"
                                    >
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            @click="
                                                editingPreference = {
                                                    id: p.id,
                                                    text: p.text,
                                                }
                                            "
                                            >Edit</Button
                                        >
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            @click="removePreference(p)"
                                            >Remove</Button
                                        >
                                    </span>
                                </template>
                            </li>
                        </ul>
                    </div>

                    <!-- One collection, such as Notes: a card per record -->
                    <div v-else-if="openCollection" class="space-y-4">
                        <div class="flex items-start justify-between gap-4">
                            <p class="text-muted-foreground">
                                {{
                                    openCollection.about ??
                                    "Records this factory's agents keep."
                                }}
                                Agents keep them with
                                {{ openCollection.key }}_save and read them with
                                {{ openCollection.key }}_list and
                                {{ openCollection.key }}_read.
                            </p>
                            <span
                                class="shrink-0 rounded border px-2 py-0.5 text-xs text-muted-foreground"
                                >{{ openCollection.records }}
                                {{
                                    openCollection.records === 1
                                        ? 'record'
                                        : 'records'
                                }}</span
                            >
                        </div>
                        <p
                            v-if="!openCollection.items.length"
                            class="text-muted-foreground"
                        >
                            None yet.
                        </p>
                        <article
                            v-for="r in openCollection.items"
                            :key="r.id"
                            class="rounded-md border p-4"
                            data-testid="collection-record"
                        >
                            <div class="flex items-start justify-between gap-3">
                                <h3 class="font-semibold">
                                    {{ recordTitle(openCollection, r) }}
                                </h3>
                                <button
                                    v-if="canManage"
                                    type="button"
                                    class="text-muted-foreground hover:text-destructive"
                                    :aria-label="`Delete ${recordTitle(openCollection, r)}`"
                                    @click="removeRecord(openCollection, r)"
                                >
                                    <Trash2 class="size-4" />
                                </button>
                            </div>
                            <p
                                class="mt-1 flex flex-wrap items-center gap-2 text-xs text-muted-foreground"
                            >
                                <span
                                    class="rounded bg-muted px-1.5 py-0.5 font-mono"
                                    >{{ openCollection.key }}-{{ r.id }}</span
                                >
                                <Badge variant="outline">{{
                                    r.created_by
                                }}</Badge>
                                <span
                                    >{{ r.update_count }}
                                    {{
                                        r.update_count === 1
                                            ? 'update'
                                            : 'updates'
                                    }}</span
                                >
                                <span>created {{ ago(r.created_at) }}</span>
                                <span v-if="r.update_count"
                                    >updated {{ ago(r.updated_at) }} by
                                    {{ r.updated_by }}</span
                                >
                            </p>
                            <div class="mt-3 space-y-2">
                                <template
                                    v-for="f in openCollection.fields"
                                    :key="f.name"
                                >
                                    <div
                                        v-if="
                                            f.name !==
                                                titleField(openCollection) &&
                                            r[f.name] !== null &&
                                            r[f.name] !== undefined &&
                                            r[f.name] !== ''
                                        "
                                    >
                                        <MarkdownContent
                                            v-if="f.type === 'markdown'"
                                            :source="String(r[f.name])"
                                        />
                                        <p v-else>
                                            <span
                                                class="text-xs text-muted-foreground"
                                                >{{ f.name }}</span
                                            >
                                            {{ r[f.name] }}
                                        </p>
                                    </div>
                                </template>
                            </div>
                        </article>
                    </div>

                    <div v-else-if="tab === 'theme'" class="space-y-4">
                        <div class="space-y-2">
                            <h3 class="font-medium">Mode</h3>
                            <p class="text-muted-foreground">
                                Light, dark or follow your system. This applies
                                to you in this browser.
                            </p>
                            <AppearanceTabs />
                        </div>
                        <div v-if="base" class="space-y-2">
                            <h3 class="font-medium">
                                Agent theme{{
                                    settings?.agent
                                        ? ` · ${settings.agent.name}`
                                        : ''
                                }}
                            </h3>
                            <p class="text-muted-foreground">
                                The palette of the workspace while this agent is
                                open, for everyone. Give each agent its own to
                                tell them apart.
                            </p>
                            <div class="flex gap-2">
                                <Button
                                    v-for="t in [
                                        'default',
                                        'midnight',
                                        'deep-ocean',
                                        'neon-blue',
                                        'light-green',
                                        'sunset',
                                        'forest',
                                    ]"
                                    :key="t"
                                    size="sm"
                                    :variant="
                                        theme === t ? 'default' : 'outline'
                                    "
                                    :disabled="!canManage"
                                    @click="
                                        router.patch(
                                            `${base}/theme`,
                                            { theme: t },
                                            saved('Theme changed.'),
                                        )
                                    "
                                    >{{ t }}</Button
                                >
                            </div>
                        </div>
                    </div>

                    <NavBarsSettings
                        v-else-if="tab === 'navbars'"
                        :factory-name="factoryName"
                        :sections="sectionState"
                        @section="setSection"
                    />

                    <dl v-else class="grid grid-cols-[9rem_1fr] gap-y-2">
                        <template v-for="[key, what] in HOTKEYS" :key="key"
                            ><dt class="font-mono">{{ key }}</dt>
                            <dd>{{ what }}</dd></template
                        >
                    </dl>
                </div>
            </div>
        </DialogContent>
    </Dialog>
</template>
