<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { useConnectionStatus, useEcho } from '@laravel/echo-vue';
import { useEventListener, useIntervalFn } from '@vueuse/core';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import ContextBar from '@/components/factory/ContextBar.vue';
import FactoryAgent from '@/components/factory/FactoryAgent.vue';
import FactoryFocus from '@/components/factory/FactoryFocus.vue';
import FactoryResources from '@/components/factory/FactoryResources.vue';
import MetaFocus from '@/components/factory/MetaFocus.vue';
import PaneResizer from '@/components/factory/PaneResizer.vue';
import TeamRoom from '@/components/factory/TeamRoom.vue';
import TeamSwitcher from '@/components/factory/TeamSwitcher.vue';
import {
    registerCommands,
    useCommandPalette,
} from '@/composables/useCommandPalette';
import { SIZE_LIMITS, useFactoryLayout } from '@/composables/useFactoryLayout';
import { useSettingsDialog } from '@/composables/useSettingsDialog';
import { costLabel, costTitle } from '@/lib/cost';
import type { Command } from '@/lib/palette';
import type {
    AgentListPayload,
    AgentSummary,
    BlueprintDetail,
    ChangeFocus,
    FocusRequest,
    ApprovalView,
    DoneWithoutYouView,
    ContextInfo,
    Conversation,
    ConversationSummary,
    CopyChanges,
    CostToday,
    DecisionView,
    FactorySummary,
    MemberPreset,
    PageNode,
    PageView,
    RoomSummary,
    RoomView,
    SelectedItem,
    TeamMember,
    WorkItemSummary,
} from '@/types/factory';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Factories', href: '/factories' }],
    },
});

const props = defineProps<{
    factory: FactorySummary;
    agent: AgentSummary | null;
    team: TeamMember[];
    teamLimit: number;
    presets: MemberPreset[];
    rooms: RoomSummary[];
    room: RoomView | null;
    me: string;
    can: { manage: boolean };
    conversations: ConversationSummary[];
    conversation: Conversation | null;
    workItems: WorkItemSummary[];
    copy: CopyChanges | null;
    selectedItem: SelectedItem | null;
    pages: PageNode[];
    page: PageView | null;
    pendingApprovals: number;
    approvals: ApprovalView[];
    pendingDecisions: number;
    decisions: DecisionView[];
    doneWithoutYou: DoneWithoutYouView[];
    context: ContextInfo | null;
    theme: string;
    active: boolean;
    nextJob: { name: string; at: string } | null;
    cost: CostToday;
    agentList: AgentListPayload | null;
    blueprint: BlueprintDetail | null;
    change: ChangeFocus | null;
    focus: FocusRequest | null;
}>();

const { panels, sizes, resize, reset, split, resizeSplit, resetSplit } =
    useFactoryLayout();
const { currentFactory, lastFactory, openSettings } = useSettingsDialog();

// Tell the app-wide settings popup which factory this page is.
watch(
    () => props.factory.uuid,
    (uuid) => {
        currentFactory.value = uuid;
        lastFactory.value = uuid;
    },
    { immediate: true },
);
onBeforeUnmount(() => (currentFactory.value = null));

const base = computed(() => `/factories/${props.factory.uuid}`);
const errors = computed(() => usePage().props.errors as Record<string, string>);

// The grid always has five tracks: resources, divider, focus, divider, agent. A hidden pane's track is 0px, so the
// browser can animate a pane's width from or to zero when it is toggled.
const columns = computed(() => {
    const { list, agent } = panels.value;

    // Without the focus pane, the side panes share the whole width.
    if (!panels.value.focus) {
        if (list && agent) {
            const left = `max(0px, min(${split.value}px, calc(100% - ${SIZE_LIMITS.agent.min + 6}px)))`;
            return `${left} 6px 0px 0px calc(100% - 6px - ${left})`;
        }
        if (agent)
            return `0px 0px 0px 0px max(${SIZE_LIMITS.agent.min}px, 100%)`;
        if (list) return '100% 0px 0px 0px 0px';
        return '0px 0px 0px 0px 0px';
    }

    return [
        list ? `${sizes.value.list}px` : '0px',
        list ? '6px' : '0px',
        'minmax(0,1fr)',
        agent ? '6px' : '0px',
        agent
            ? `minmax(${SIZE_LIMITS.agent.min}px,${sizes.value.agent}px)`
            : 'minmax(0px,0px)',
    ].join(' ');
});

// The side panes slide in and out. The grid animates its columns only for a moment after a toggle, so dragging a
// divider stays immediate, and a pane stays mounted until it has slid out.
const SLIDE_MS = 200;
const sliding = ref(false);
const mounted = ref({ list: panels.value.list, agent: panels.value.agent });
let slideTimer: ReturnType<typeof setTimeout> | undefined;

watch(
    () => [panels.value.list, panels.value.agent] as const,
    ([list, agent]) => {
        sliding.value = true;
        mounted.value = {
            list: list || mounted.value.list,
            agent: agent || mounted.value.agent,
        };
        clearTimeout(slideTimer);
        slideTimer = setTimeout(() => {
            sliding.value = false;
            mounted.value = {
                list: panels.value.list,
                agent: panels.value.agent,
            };
        }, SLIDE_MS);
    },
);
onBeforeUnmount(() => clearTimeout(slideTimer));

// While a pane slides, its content keeps its width and moves with the pane's inner edge instead of squeezing.
const slideWidth = (which: 'list' | 'agent') => {
    if (!sliding.value) return undefined;
    const width = panels.value.focus
        ? sizes.value[which]
        : SIZE_LIMITS[which].min;
    return { minWidth: `${width}px` };
};

// What the page needs again after something changed.
const liveProps = () => [
    'agent',
    'team',
    'rooms',
    'room',
    'me',
    'conversations',
    'conversation',
    'workItems',
    'copy',
    'selectedItem',
    'pages',
    'page',
    'pendingApprovals',
    'approvals',
    'pendingDecisions',
    'decisions',
    'doneWithoutYou',
    'context',
    'theme',
    'active',
    'nextJob',
    'cost',
    'agentList',
    'blueprint',
    'change',
    'focus',
];
const refresh = () => router.reload({ only: liveProps() });

// An agent pointed the person's screen at something (focus_ui). The page follows each request once, and only one made
// in the last minute; the first one seen on opening the page is taken as already followed.
const followed = ref<number | null>(props.focus?.id ?? null);
watch(
    () => props.focus,
    (focus) => {
        if (!focus || focus.id === followed.value) return;
        followed.value = focus.id;
        router.visit(`${base.value}?${focus.query}`, { preserveScroll: true });
        toast(`${focus.by} is showing you this`);
    },
);

// Live updates arrive over Reverb and only trigger a refetch. Polling runs while work is active as a fallback.
useEcho(`factory.${props.factory.uuid}`, '.factory.updated', refresh);
const { pause, resume } = useIntervalFn(refresh, 3000, { immediate: false });
watch(
    () => props.active,
    (active) => (active ? resume() : pause()),
    { immediate: true },
);
// Without a live connection nothing announces work that starts by itself, such as a scheduled job firing. So while the
// socket is down the page asks again every few seconds, as long as the tab is in view.
const socket = useConnectionStatus();
useIntervalFn(
    () =>
        socket.value !== 'connected' &&
        !props.active &&
        document.visibilityState === 'visible' &&
        refresh(),
    5000,
);
// Approvals and questions both wait for a person, in the same place, so they are counted together.
const waiting = computed(() => props.pendingApprovals + props.pendingDecisions);
// Approvals and questions are both answered above the message box in the agent pane, so that is what opens.
const reviewWaiting = () => (panels.value.agent = true);
// When a new approval or question appears, say so and offer to go straight to it.
watch(waiting, (now, before) => {
    if (now > before) {
        toast.warning(
            now === 1
                ? 'An agent is waiting for you'
                : `${now} requests are waiting for you`,
            {
                duration: 20000,
                action: {
                    label: 'Review',
                    onClick: reviewWaiting,
                },
            },
        );
    }
});
// When an agent deletes or dismisses something on its own, say so and offer to go to it, where it can be undone.
watch(
    () => props.doneWithoutYou.length,
    (now, before) => {
        if (now > before) {
            toast.info(
                `${props.doneWithoutYou[0].actor}: ${props.doneWithoutYou[0].summary}`,
                {
                    duration: 20000,
                    action: { label: 'Undo or keep', onClick: reviewWaiting },
                },
            );
        }
    },
);
watch(
    () => props.theme,
    (t) => (document.documentElement.dataset.theme = t),
    { immediate: true },
);
onBeforeUnmount(() => delete document.documentElement.dataset.theme);

// The status line: who is working, or idle with a countdown to the next scheduled job.
const working = computed(() => props.team.filter((m) => m.working));
// An agent that says only the person can unblock it is shown first, whoever is open.
const needsYou = computed(() =>
    props.team.find((m) => m.status?.state === 'needs-person'),
);
// Otherwise the line carries what the open agent last said about where it stands.
const said = computed(() => props.team.find((m) => m.current)?.status ?? null);
const now = ref(Date.now());
useIntervalFn(() => (now.value = Date.now()), 1000);
const untilNextJob = computed(() => {
    if (!props.nextJob) return null;
    const seconds = Math.max(
        0,
        Math.round((new Date(props.nextJob.at).getTime() - now.value) / 1000),
    );
    if (seconds < 90) return `${seconds}s`;
    if (seconds < 5400) return `${Math.round(seconds / 60)}m`;
    return `${Math.round(seconds / 3600)}h`;
});
// A job that has just come due fires on the server's next minute, so the page asks again to pick up its run.
watch(untilNextJob, (left) => left === '0s' && refresh());

const palette = useCommandPalette();

// The team switcher. Switching keeps the open page or work item and shows the other agent's conversations.
const teamOpen = ref(false);
// True while the backtick is held down after opening the switcher, so releasing it jumps to the highlighted agent.
const teamHeld = ref(false);
const switchAgent = (handle: string) =>
    router.get(base.value, {
        m: handle,
        ...(props.page ? { page: props.page.id } : {}),
        ...(props.selectedItem ? { item: props.selectedItem.id } : {}),
    });

const cid = () =>
    props.conversation ? { conversation: props.conversation.id } : {};

const commands = computed<Command[]>(() => {
    const list: Command[] = [];

    list.push({
        id: 'team:open',
        group: 'Team',
        label: 'Switch agent',
        hint: '`',
        run: () => (teamOpen.value = true),
    });
    for (const m of props.team.filter((t) => !t.current)) {
        list.push({
            id: `team:${m.handle}`,
            group: 'Team',
            label: `Open ${m.name}`,
            hint: m.role === 'lead' ? 'lead' : m.handle,
            run: () => switchAgent(m.handle),
        });
    }
    list.push({
        id: 'conv:new',
        group: 'Conversation',
        label: 'New conversation',
        run: () => router.post(`${base.value}/conversations`),
    });
    for (const r of props.rooms) {
        list.push({
            id: `room:${r.ref}`,
            group: 'Team conversation',
            label: `${r.ref} ${r.title}`,
            hint: r.status,
            run: () => router.get(base.value, { open: r.ref, ...cid() }),
        });
    }
    for (const c of props.conversations) {
        list.push({
            id: `conv:${c.id}`,
            group: 'Conversation',
            label: c.title,
            run: () => router.get(base.value, { conversation: c.id }),
        });
    }
    props.pages
        .filter((p) => p.kind === 'page')
        .forEach((p, i) => {
            list.push({
                id: `page:${p.id}`,
                group: 'Page',
                label: p.title,
                hint: i < 9 ? String(i + 1) : undefined,
                run: () => router.get(base.value, { page: p.id, ...cid() }),
            });
        });
    list.push({
        id: 'page:new',
        group: 'Page',
        label: 'New page',
        run: () =>
            router.post(`${base.value}/pages`, {
                title: 'Untitled page',
                kind: 'page',
            }),
    });
    for (const w of props.workItems) {
        list.push({
            id: `item:${w.id}`,
            group: 'Work item',
            label: w.title,
            hint: w.status,
            run: () => router.get(base.value, { item: w.id, ...cid() }),
        });
    }
    if (props.selectedItem) {
        const id = props.selectedItem.id;
        list.push({
            id: 'item:run',
            group: 'Work item',
            label: `Run "${props.selectedItem.title}"`,
            run: () =>
                router.post(
                    `${base.value}/work-items/${id}/run`,
                    {},
                    { preserveScroll: true },
                ),
        });
    }
    if (props.page || props.selectedItem || props.room) {
        list.push({
            id: 'close',
            group: 'View',
            label: 'Close the open page, work item or team conversation',
            hint: "'",
            run: () => router.get(base.value, cid()),
        });
    }
    list.push({
        id: 'pane:list',
        group: 'View',
        label: 'Toggle the resources pane',
        hint: '[',
        run: () => (panels.value.list = !panels.value.list),
    });
    list.push({
        id: 'pane:focus',
        group: 'View',
        label: 'Toggle the focus pane',
        hint: '\\',
        run: () => (panels.value.focus = !panels.value.focus),
    });
    list.push({
        id: 'pane:agent',
        group: 'View',
        label: 'Toggle the agent pane',
        hint: ']',
        run: () => (panels.value.agent = !panels.value.agent),
    });

    return list;
});

// These appear in the app-wide palette while this page is open.
registerCommands(() => commands.value);

function pageSend(message: string, pageId: number) {
    if (!props.conversation) return;
    router.post(
        `${base.value}/pages/${pageId}/send`,
        { message, conversation: props.conversation.id },
        { preserveScroll: true },
    );
}

useEventListener(window, 'keydown', (e: KeyboardEvent) => {
    const el = e.target as HTMLElement;
    const typing = ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName);

    // Esc drops focus from anything (field, button, link) so the hotkeys work again.
    if (e.key === 'Escape') return el !== document.body && el.blur();
    if (
        typing ||
        teamOpen.value ||
        e.metaKey ||
        e.ctrlKey ||
        e.altKey ||
        el.isContentEditable
    )
        return;

    if (e.key === '`' || e.key === '~') {
        teamOpen.value = true;
        teamHeld.value = !e.repeat;
    } else if (e.key === '[') panels.value.list = !panels.value.list;
    else if (e.key === '\\') panels.value.focus = !panels.value.focus;
    else if (e.key === ']') panels.value.agent = !panels.value.agent;
    else if (e.key === "'")
        router.get(
            base.value,
            props.conversation ? { conversation: props.conversation.id } : {},
        );
    else if (e.key === '/') document.getElementById('message-box')?.focus();
    else if (/^[1-9]$/.test(e.key)) {
        const target = props.pages.filter((p) => p.kind === 'page')[
            Number(e.key) - 1
        ];
        if (target)
            router.get(base.value, {
                page: target.id,
                ...(props.conversation
                    ? { conversation: props.conversation.id }
                    : {}),
            });
        else return;
    } else return;

    e.preventDefault();
});
</script>

<template>
    <Head :title="factory.name" />

    <div class="flex h-[calc(100svh-4.5rem)] flex-col border-t">
        <div
            class="flex items-center justify-between gap-3 border-b px-4 py-1 text-xs text-muted-foreground"
        >
            <span class="flex min-w-0 items-center gap-3">
                <TeamSwitcher
                    v-model:open="teamOpen"
                    v-model:held="teamHeld"
                    :base="base"
                    :factory-name="factory.name"
                    :team="team"
                    :limit="teamLimit"
                    :presets="presets"
                    :can-manage="can.manage"
                    @select="switchAgent"
                />
                <span class="truncate"
                    >{{ factory.name }} · {{ factory.project }}</span
                >
                <span
                    class="flex shrink-0 items-center gap-1.5 rounded border px-2 py-0.5"
                    data-testid="team-status"
                >
                    <span
                        class="size-1.5 rounded-full"
                        :class="
                            working.length
                                ? 'animate-pulse bg-emerald-500'
                                : 'bg-muted-foreground/50'
                        "
                    />
                    <span class="text-foreground">{{
                        working.length
                            ? `Working: ${working.map((m) => m.name).join(', ')}`
                            : 'Idle'
                    }}</span>
                    <span
                        v-if="needsYou"
                        class="font-medium text-amber-600"
                        data-testid="needs-you"
                        >· {{ needsYou.name }} needs you{{
                            needsYou.status?.text
                                ? `: ${needsYou.status.text}`
                                : ''
                        }}</span
                    >
                    <span
                        v-else-if="said && said.state !== 'idle'"
                        class="max-w-64 truncate"
                        :title="said.text ?? undefined"
                        data-testid="agent-status"
                        >· {{ said.state
                        }}{{ said.text ? `: ${said.text}` : '' }}</span
                    >
                    <span
                        v-if="nextJob && untilNextJob"
                        :title="`Scheduled job: ${nextJob.name}`"
                        >· {{ nextJob.name }} in {{ untilNextJob }}</span
                    >
                </span>
            </span>
            <span class="flex items-center gap-3">
                <span
                    class="text-foreground"
                    :title="costTitle(cost.tokens, cost.unpriced_tokens)"
                    data-testid="cost-today"
                    >{{ costLabel(cost.total, cost.unpriced_tokens) }}</span
                >
                <button
                    v-if="waiting"
                    class="font-medium text-amber-600 underline"
                    @click="reviewWaiting"
                >
                    {{ waiting }} waiting for you
                </button>
                <button class="underline" @click="palette.show()">
                    Commands (⌘K)
                </button>
                <button class="underline" @click="openSettings()">
                    Settings (⌘,)
                </button>
            </span>
        </div>
        <ContextBar
            v-if="context && context.bar === 'full'"
            :context="context"
            class="border-b"
        />

        <div
            class="grid min-h-0 flex-1 overflow-x-auto"
            :class="
                sliding &&
                'motion-safe:transition-[grid-template-columns] motion-safe:duration-200 motion-safe:ease-out'
            "
            :style="{ gridTemplateColumns: columns }"
        >
            <div
                v-if="mounted.list"
                class="col-start-1 row-start-1 flex min-h-0 min-w-0 justify-end overflow-hidden"
            >
                <FactoryResources
                    class="w-full"
                    :style="slideWidth('list')"
                    :base="base"
                    :work-items="workItems"
                    :copy="copy"
                    :pages="pages"
                    :selected-id="selectedItem?.id ?? null"
                    :selected-page-id="page?.id ?? null"
                    :conversation-id="conversation?.id ?? null"
                    :rooms="rooms"
                    :open-room="room?.ref ?? null"
                    :is-lead="agent?.role === 'lead'"
                    :team="team"
                    :can-manage="can.manage"
                    :list="agent?.list ?? null"
                    :agent-list="agentList"
                    :selected-blueprint="blueprint?.key ?? null"
                    :selected-change="change?.id ?? null"
                />
            </div>
            <template v-if="panels.list">
                <PaneResizer
                    v-if="panels.focus"
                    class="col-start-2 row-start-1"
                    @move="resize('list', $event)"
                    @reset="reset('list')"
                />
                <PaneResizer
                    v-else-if="panels.agent"
                    class="col-start-2 row-start-1"
                    @move="resizeSplit"
                    @reset="resetSplit"
                />
            </template>
            <TeamRoom
                v-if="panels.focus && room"
                class="col-start-3 row-start-1"
                :base="base"
                :room="room"
                :me="me"
                :can-manage="can.manage"
                :lines="agent?.chat_lines ?? 0"
                :team="team"
            />
            <MetaFocus
                v-else-if="panels.focus && (blueprint || change)"
                class="col-start-3 row-start-1"
                :base="base"
                :blueprint="blueprint"
                :change="change"
                :can-manage="can.manage"
            />
            <FactoryFocus
                v-else-if="panels.focus"
                class="col-start-3 row-start-1"
                :base="base"
                :factory="factory"
                :agent="agent"
                :work-items="workItems"
                :rooms="rooms"
                :can-manage="can.manage"
                :item="selectedItem"
                :page="page"
                :team="team"
                :conversation-id="conversation?.id ?? null"
                :busy="
                    ['thinking', 'stopping'].includes(
                        conversation?.turn_status ?? '',
                    )
                "
                @page-send="pageSend"
            />
            <PaneResizer
                v-if="panels.agent && panels.focus"
                class="col-start-4 row-start-1"
                @move="resize('agent', -$event)"
                @reset="reset('agent')"
            />
            <div
                v-if="mounted.agent"
                class="col-start-5 row-start-1 flex min-h-0 min-w-0 overflow-hidden"
            >
                <FactoryAgent
                    class="w-full"
                    :style="slideWidth('agent')"
                    :base="base"
                    :agent="agent"
                    :conversations="conversations"
                    :conversation="conversation"
                    :errors="errors"
                    :context="context"
                    :can-manage="can.manage"
                    :decisions="decisions"
                    :approvals="approvals"
                    :done-without-you="doneWithoutYou"
                />
            </div>
        </div>
    </div>
</template>
