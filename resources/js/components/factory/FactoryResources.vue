<script setup lang="ts">
import {
    Archive,
    ArrowDown,
    ArrowUp,
    Check,
    ChevronDown,
    ChevronRight,
    Plus,
    RotateCcw,
} from '@lucide/vue';
import { Link, router } from '@inertiajs/vue3';
import { useStorage } from '@vueuse/core';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import NavBar from '@/components/factory/NavBar.vue';
import PageTree from '@/components/factory/PageTree.vue';
import { Badge } from '@/components/ui/badge';
import { confirmAction } from '@/composables/useConfirm';
import { useNavBars } from '@/composables/useNavBars';
import { openFile } from '@/composables/useOpenFile';
import type { SectionId } from '@/lib/navbars';
import { ago } from '@/lib/time';
import { plainTitle } from '@/lib/markdown';
import type {
    AgentListKind,
    AgentListPayload,
    CopyChanges,
    PageNode,
    PullRequestRow,
    RoomSummary,
    TeamMember,
    WorkItemSummary,
    WorktreeRow,
} from '@/types/factory';

const props = defineProps<{
    base: string;
    workItems: WorkItemSummary[];
    /** What agents changed in the factory's copy outside a run, so the person sees it and how to take it. */
    copy?: CopyChanges | null;
    /** The person's checkout and each agent's own worktree, shown to an agent with the Worktrees harness. */
    worktrees?: WorktreeRow[];
    /** Open GitHub pull requests from the factory's agent branches, waiting for the person's review. */
    pullRequests?: PullRequestRow[];
    pages: PageNode[];
    selectedId: number | null;
    selectedPageId: number | null;
    conversationId: string | null;
    rooms?: RoomSummary[];
    openRoom?: string | null;
    isLead?: boolean;
    /** The team, so a new conversation can be started with chosen members. */
    team?: TeamMember[];
    /** Owners close, reopen and archive conversations. */
    canManage?: boolean;
    /** The open agent's one list. When it keeps one, the pane shows only that list. */
    list?: AgentListKind | null;
    /** The open agent's harnesses. Pages, conversations and work items each show only when the agent has that harness. */
    harnesses?: string[];
    agentHandle?: string | null;
    agentList?: AgentListPayload | null;
    selectedBlueprint?: string | null;
    selectedChange?: number | null;
}>();

// The pane shows what the open agent works with: a section for each harness it has on (switched in Settings, Harness),
// beside the one list some agents keep (blueprints, changes). A member sees only the conversations it is in.
const { itemsOf, sectionIndex } = useNavBars();
// Each section takes the place a person gave it in Settings, Nav Bars.
const at = (section: SectionId) => ({ order: sectionIndex(section) * 2 });
const has = (harness: string) => (props.harnesses ?? []).includes(harness);
// Pages, conversations, work items and worktrees fold to their header. The choice is remembered on this browser.
const collapsed = useStorage<Record<string, boolean>>(
    'factory.resources.collapsed',
    {},
);
const toggle = (section: string) =>
    (collapsed.value = {
        ...collapsed.value,
        [section]: !collapsed.value[section],
    });
const myRooms = computed(() =>
    props.isLead
        ? (props.rooms ?? [])
        : (props.rooms ?? []).filter((r) =>
              r.members.some((m) => m.handle === props.agentHandle),
          ),
);
const blueprintRows = computed(() =>
    props.agentList?.kind === 'blueprints' ? props.agentList.blueprints : [],
);
const changeList = computed(() =>
    props.agentList?.kind === 'changes' && props.agentList.factory
        ? { ...props.agentList, factory: props.agentList.factory }
        : null,
);

// A person opens a draft pull request from a member's worktree: its changes are committed to its branch and pushed.
const opening = ref<string | null>(null);
const openPullRequest = async (w: WorktreeRow) => {
    if (!w.handle || opening.value) return;
    const ok = await confirmAction({
        title: `Open a pull request from ${w.branch}?`,
        description: `${w.name}'s uncommitted changes are committed to ${w.branch}, the branch is pushed to GitHub, and a draft pull request opens against your checkout's branch.`,
        confirmLabel: 'Open pull request',
    });
    if (!ok) return;
    opening.value = w.handle;
    router.post(
        `${props.base}/team/${w.handle}/pull-request`,
        {},
        {
            preserveScroll: true,
            onError: (e) => toast.error(e.pull_request ?? 'Could not open it.'),
            onFinish: () => (opening.value = null),
        },
    );
};

// Which worktrees show their changed files, and the one file whose diff is open in each.
const openTrees = ref<string[]>([]);
const toggleTree = (handle: string) =>
    (openTrees.value = openTrees.value.includes(handle)
        ? openTrees.value.filter((x) => x !== handle)
        : [...openTrees.value, handle]);
const diffs = ref<
    Record<string, { path: string; text: string | null; loading: boolean }>
>({});
const showDiff = async (handle: string, path: string) => {
    if (diffs.value[handle]?.path === path) {
        const { [handle]: _closed, ...rest } = diffs.value;
        diffs.value = rest;
        return;
    }
    diffs.value = {
        ...diffs.value,
        [handle]: { path, text: null, loading: true },
    };
    let text = 'Could not load the diff.';
    try {
        const res = await fetch(
            `${props.base}/team/${handle}/diff?path=${encodeURIComponent(path)}`,
            {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            },
        );
        const body = await res.json();
        text = res.ok ? body.diff || 'No changes.' : (body.message ?? text);
    } catch {
        // The message above stands.
    }
    if (diffs.value[handle]?.path === path)
        diffs.value = {
            ...diffs.value,
            [handle]: { path, text, loading: false },
        };
};
const lineClass = (line: string) =>
    line.startsWith('+') && !line.startsWith('+++')
        ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
        : line.startsWith('-') && !line.startsWith('---')
          ? 'bg-red-500/10 text-red-700 dark:text-red-300'
          : line.startsWith('@@')
            ? 'text-sky-600 dark:text-sky-400'
            : 'text-muted-foreground';

// Which pull requests show their files.
const openPrs = ref<number[]>([]);
const togglePr = (n: number) =>
    (openPrs.value = openPrs.value.includes(n)
        ? openPrs.value.filter((x) => x !== n)
        : [...openPrs.value, n]);
const reviewLabel: Record<string, string> = {
    APPROVED: 'approved',
    CHANGES_REQUESTED: 'changes requested',
    REVIEW_REQUIRED: 'review required',
};

// A new conversation, started from the list. Everyone on the team is in it unless unticked, so Start alone is enough.
// The lead is in every conversation. A first message is optional: without one the conversation opens empty.
const composing = ref(false);
const draft = ref('');
const draftTo = ref<string[]>([]);
const sending = ref(false);
const members = computed(() =>
    (props.team ?? []).filter((m) => m.role !== 'lead'),
);
const lead = computed(() => (props.team ?? []).find((m) => m.role === 'lead'));
const everyone = computed(
    () =>
        members.value.length > 0 &&
        members.value.every((m) => draftTo.value.includes(m.handle)),
);
const compose = () => {
    composing.value = !composing.value;
    draft.value = '';
    draftTo.value = members.value.map((m) => m.handle);
};
const toggleEveryone = () =>
    (draftTo.value = everyone.value ? [] : members.value.map((m) => m.handle));
const start = () => {
    if (sending.value) return;
    sending.value = true;
    router.post(
        `${props.base}/rooms`,
        {
            text: draft.value.trim() || null,
            to: draftTo.value,
            conversation: props.conversationId,
        },
        {
            preserveScroll: true,
            onSuccess: () => (composing.value = false),
            onError: (e) =>
                toast.error(e.room ?? e.text ?? 'Could not start it.'),
            onFinish: () => (sending.value = false),
        },
    );
};

// Close (the work is done), reopen, or archive (out of this list, kept in Settings) straight from the card.
const setStatus = (r: RoomSummary, status: RoomSummary['status']) =>
    router.patch(
        `${props.base}/rooms/${r.ref}`,
        { status },
        {
            preserveScroll: true,
            onSuccess: () => {
                if (status === 'archived') {
                    toast.success(`${r.ref} archived. It is kept in Settings.`);
                    // The archived conversation leaves the list, so it stops being the open one too.
                    if (r.ref === props.openRoom)
                        router.visit(
                            `${props.base}${props.conversationId ? `?conversation=${props.conversationId}` : ''}`,
                            { preserveScroll: true },
                        );
                }
            },
            onError: (e) => toast.error(e.room ?? 'Could not change it.'),
        },
    );

// The team's conversations are the chats of this list. Open is still going, Done was closed. Archived ones are in Settings.
type Bucket = 'all' | 'open' | 'done';
const bucket = useStorage<Bucket>('factory.teamBucket', 'all');
const BUCKETS: [Bucket, string][] = [
    ['all', 'All'],
    ['open', 'Open'],
    ['done', 'Done'],
];
const roomBucket = (r: RoomSummary): Exclude<Bucket, 'all'> =>
    r.status === 'closed' ? 'done' : 'open';
const roomsIn = (b: Bucket) =>
    myRooms.value.filter((r) => b === 'all' || roomBucket(r) === b);

// A person's view of the list, remembered in this browser. "active" is everything not dismissed.
const filter = useStorage('factory.workFilter', 'active');
const STATUSES = ['pending', 'running', 'completed', 'failed', 'dismissed'];
const count = (status: string) =>
    props.workItems.filter((w) => w.status === status).length;
// Newest first, with a heading where the time range changes: Today, Yesterday, This week, Older.
const rangeOf = (iso: string | null) => {
    if (!iso) return 'Older';
    const days = Math.floor(
        (new Date().setHours(0, 0, 0, 0) - new Date(iso).setHours(0, 0, 0, 0)) /
            86_400_000,
    );

    return days <= 0
        ? 'Today'
        : days === 1
          ? 'Yesterday'
          : days < 7
            ? 'This week'
            : 'Older';
};
const sort = useStorage<'newest' | 'oldest'>('factory.workSort', 'newest');
const toggleSort = () =>
    (sort.value = sort.value === 'newest' ? 'oldest' : 'newest');
const shown = computed(() =>
    [...props.workItems]
        .sort((a, b) => (sort.value === 'newest' ? b.id - a.id : a.id - b.id))
        .filter(
            (w) =>
                w.id === props.selectedId ||
                (filter.value === 'active'
                    ? w.status !== 'dismissed'
                    : filter.value === 'all' || w.status === filter.value),
        )
        .map((item, index, all) => ({
            item,
            heading:
                index === 0 ||
                rangeOf(all[index - 1].created_at) !== rangeOf(item.created_at)
                    ? rangeOf(item.created_at)
                    : null,
        })),
);

// What the filter shows, without the selected item that is kept on screen for other reasons. Running and dismissed items are not cleared.
const clearable = computed(() =>
    props.workItems.filter(
        (w) =>
            (filter.value === 'active'
                ? w.status !== 'dismissed'
                : filter.value === 'all' || w.status === filter.value) &&
            !['running', 'dismissed'].includes(w.status),
    ),
);
const clear = async () => {
    const ok = await confirmAction({
        title: `Clear ${clearable.value.length} work item${clearable.value.length === 1 ? '' : 's'}?`,
        description:
            'They leave the list without being run. The record keeps them as dismissed.',
        confirmLabel: 'Clear',
    });
    if (ok)
        router.post(
            `${props.base}/work-items/clear`,
            { ids: clearable.value.map((w) => w.id) },
            {
                preserveScroll: true,
                onError: (e) =>
                    toast.error(e.clear ?? 'Could not clear these work items.'),
            },
        );
};

const href = (extra: Record<string, string | number | null>) => {
    const query = new URLSearchParams();
    if (props.conversationId) query.set('conversation', props.conversationId);
    for (const [key, value] of Object.entries(extra))
        if (value) query.set(key, String(value));
    const q = query.toString();
    return q ? `${props.base}?${q}` : props.base;
};
</script>

<template>
    <section class="@container flex min-h-0 flex-col" aria-label="Resources">
        <!-- The resources bar: what a person put in it in Settings, Nav Bars. It starts empty. -->
        <NavBar
            v-if="itemsOf('list').length"
            bar="list"
            class="border-b px-4 py-2 text-sm"
        />
        <div class="flex min-h-0 flex-1 flex-col overflow-y-auto">
            <div v-if="list === 'blueprints'" :style="at('blueprints')">
                <header class="px-4 py-2 text-sm">
                    <span class="font-semibold">Blueprints</span>
                    <p class="text-xs text-muted-foreground">
                        The templates new factories start from.
                    </p>
                </header>
                <Link
                    v-for="b in blueprintRows"
                    :key="b.key"
                    :href="`${base}?blueprint=${b.key}&v=${b.newest}`"
                    preserve-scroll
                    class="mx-2 mb-1 block rounded-md border px-3 py-2 text-sm hover:bg-muted"
                    :class="{ 'bg-muted': selectedBlueprint === b.key }"
                    data-testid="blueprint-row"
                >
                    <span class="flex items-center justify-between gap-2">
                        <span class="truncate font-medium">{{ b.name }}</span>
                        <span class="text-xs text-muted-foreground"
                            >v{{ b.active ?? '-' }}</span
                        >
                    </span>
                    <span
                        class="flex items-center justify-between gap-2 text-xs text-muted-foreground"
                    >
                        <span
                            >{{ b.harnesses }} harnesses ·
                            {{ b.factories }} running</span
                        >
                        <span
                            :class="
                                b.state === 'in sync'
                                    ? 'text-emerald-600'
                                    : 'text-amber-600'
                            "
                            data-testid="blueprint-state"
                            >● {{ b.state }}</span
                        >
                    </span>
                </Link>
            </div>

            <div v-if="list === 'changes'" :style="at('changes')">
                <header class="px-4 py-2 text-sm">
                    <span class="font-semibold">Change log</span>
                    <p v-if="changeList" class="text-xs text-muted-foreground">
                        How
                        <a
                            :href="`/factories/${changeList.factory.uuid}`"
                            class="underline-offset-2 hover:underline"
                            >{{ changeList.factory.name }}</a
                        >
                        works, newest first.
                    </p>
                    <p v-else class="text-xs text-muted-foreground">
                        This owner's factory is gone or out of reach.
                    </p>
                </header>
                <p
                    v-if="changeList && !changeList.changes.length"
                    class="px-4 text-sm text-muted-foreground"
                >
                    Nothing has changed yet.
                </p>
                <Link
                    v-for="c in changeList?.changes ?? []"
                    :key="c.id"
                    :href="`${base}?change=${c.id}`"
                    preserve-scroll
                    class="mx-2 mb-1 block rounded-md border px-3 py-2 text-sm hover:bg-muted"
                    :class="{ 'bg-muted': selectedChange === c.id }"
                    data-testid="change-row"
                >
                    <span class="flex items-center justify-between gap-2">
                        <span class="truncate font-medium"
                            >{{ c.kind }} ·
                            {{ c.subject_name ?? c.subject }}</span
                        >
                        <span class="text-xs text-muted-foreground">{{
                            ago(c.at)
                        }}</span>
                    </span>
                    <span
                        v-if="c.reason"
                        class="line-clamp-2 text-xs text-muted-foreground"
                        >{{ c.reason }}</span
                    >
                </Link>
            </div>

            <PageTree
                :style="at('pages')"
                v-if="has('pages')"
                :base="base"
                :pages="pages"
                :selected-page-id="selectedPageId"
                :conversation-id="conversationId"
                :collapsed="collapsed.pages ?? false"
                @update:collapsed="
                    (v: boolean) => (collapsed = { ...collapsed, pages: v })
                "
            />

            <div
                v-if="
                    has('team') && (isLead || myRooms.length)
                "
                :style="at('conversations')"
            >
                <header
                    class="flex flex-wrap items-center justify-between gap-x-2 gap-y-1 border-t px-4 py-2 text-sm"
                >
                    <span class="flex items-center gap-1.5">
                        <button
                            type="button"
                            class="flex items-center gap-1 font-semibold whitespace-nowrap"
                            :aria-expanded="!collapsed.conversations"
                            data-testid="section-toggle-conversations"
                            @click="toggle('conversations')"
                        >
                            <component
                                :is="
                                    collapsed.conversations
                                        ? ChevronRight
                                        : ChevronDown
                                "
                                class="size-3.5 text-muted-foreground"
                            />
                            Conversations
                        </button>
                        <button
                            type="button"
                            class="rounded-md border p-0.5 text-muted-foreground hover:bg-muted hover:text-foreground"
                            :aria-expanded="composing"
                            aria-label="New conversation"
                            title="New conversation"
                            data-testid="room-new"
                            @click="compose"
                        >
                            <Plus class="size-3.5" />
                        </button>
                    </span>
                    <Link
                        v-if="openRoom"
                        :href="`${base}${conversationId ? `?conversation=${conversationId}` : ''}`"
                        class="text-xs text-muted-foreground underline hover:text-foreground"
                        data-testid="room-unselect"
                        >Unselect</Link
                    >
                    <span
                        class="flex overflow-hidden rounded-md border text-xs"
                        role="group"
                        aria-label="Filter the team's conversations"
                    >
                        <button
                            v-for="[b, label] in BUCKETS"
                            :key="b"
                            type="button"
                            :aria-pressed="bucket === b"
                            class="px-2 py-0.5 not-first:border-l"
                            :class="
                                bucket === b
                                    ? 'bg-muted text-foreground'
                                    : 'text-muted-foreground'
                            "
                            @click="bucket = b"
                        >
                            {{ label }}
                            <span class="tabular-nums">{{
                                roomsIn(b).length
                            }}</span>
                        </button>
                    </span>
                </header>
                <div v-show="!collapsed.conversations">
                <form
                    v-if="composing"
                    class="mx-3 mb-2 rounded-md border p-2 text-sm"
                    data-testid="room-composer"
                    @submit.prevent="start"
                    @keydown.esc="composing = false"
                >
                    <fieldset>
                        <legend
                            class="flex w-full items-center justify-between text-xs font-medium"
                        >
                            Who is in it? Untick to leave out.
                            <button
                                v-if="members.length > 1"
                                type="button"
                                class="font-normal text-muted-foreground underline hover:text-foreground"
                                @click="toggleEveryone"
                            >
                                {{ everyone ? 'Nobody' : 'Everyone' }}
                            </button>
                        </legend>
                        <label
                            v-if="lead"
                            class="mt-1 flex items-center gap-2 text-muted-foreground"
                            title="The lead is in every conversation"
                        >
                            <input type="checkbox" checked disabled />
                            {{ lead.name }}
                            <span class="text-[11px]">always in</span>
                        </label>
                        <label
                            v-for="m in members"
                            :key="m.handle"
                            class="mt-1 flex cursor-pointer items-center gap-2"
                        >
                            <input
                                v-model="draftTo"
                                type="checkbox"
                                :value="m.handle"
                                data-testid="room-pick"
                            />
                            {{ m.name }}
                            <span
                                v-if="m.lane"
                                class="min-w-0 truncate text-[11px] text-muted-foreground"
                                >{{ m.lane }}</span
                            >
                        </label>
                    </fieldset>
                    <textarea
                        v-model="draft"
                        rows="2"
                        class="mt-2 w-full resize-none rounded border bg-transparent px-2 py-1 text-sm outline-none placeholder:text-muted-foreground"
                        placeholder="First message (optional). Enter starts."
                        aria-label="First message of the new conversation, optional"
                        @keydown.enter.exact.prevent="start"
                    />
                    <div class="mt-1 flex justify-end gap-1 text-xs">
                        <button
                            type="button"
                            class="rounded px-2 py-0.5 text-muted-foreground hover:text-foreground"
                            @click="composing = false"
                        >
                            Cancel
                        </button>
                        <button
                            type="submit"
                            class="rounded border px-2 py-0.5 text-foreground hover:bg-muted disabled:opacity-50"
                            :disabled="sending"
                            data-testid="room-start"
                        >
                            Start
                        </button>
                    </div>
                </form>
                <div
                    v-for="r in roomsIn(bucket)"
                    :key="r.ref"
                    class="group/room relative mx-3 mb-2"
                >
                    <Link
                        :href="`${base}?open=${r.ref}${conversationId ? `&conversation=${conversationId}` : ''}`"
                        class="block rounded-md border px-3 py-2 text-sm hover:bg-muted"
                        :class="{
                            'border-primary/60 bg-muted': r.ref === openRoom,
                        }"
                        data-testid="team-room-link"
                    >
                        <span class="flex items-baseline justify-between gap-2">
                            <span class="min-w-0 truncate"
                                ><span class="text-xs text-muted-foreground">{{
                                    r.ref
                                }}</span>
                                <span class="ml-1 font-semibold">{{
                                    plainTitle(r.title)
                                }}</span></span
                            >
                            <span
                                class="shrink-0 text-xs text-muted-foreground"
                                >{{ ago(r.at) }}</span
                            >
                        </span>
                        <span
                            v-if="r.last"
                            class="mt-1 line-clamp-2 text-xs text-muted-foreground"
                            ><span class="font-medium text-foreground">{{
                                r.last.author
                            }}</span>
                            {{ r.last.text }}</span
                        >
                        <span
                            class="mt-1.5 flex flex-wrap items-center gap-1 text-[11px] text-muted-foreground"
                        >
                            <span
                                v-for="m in r.members"
                                :key="m.handle"
                                class="rounded border px-1 py-px"
                                :class="{
                                    'border-primary/60 text-foreground':
                                        m.role === 'lead',
                                }"
                                >{{ m.name }}</span
                            >
                            <span class="ml-auto flex items-center gap-2">
                                <span class="flex items-center gap-1"
                                    ><span
                                        class="size-1.5 rounded-full"
                                        :class="
                                            r.working
                                                ? 'animate-pulse bg-emerald-500'
                                                : r.status === 'open'
                                                  ? 'bg-primary'
                                                  : 'bg-muted-foreground/50'
                                        "
                                    />{{
                                        r.working ? 'answering' : r.status
                                    }}</span
                                >
                                <span>{{ r.group ? 'group' : 'direct' }}</span>
                                <span
                                    :title="`${r.count} message${r.count === 1 ? '' : 's'}`"
                                    >{{ r.count }} msg</span
                                >
                            </span>
                        </span>
                    </Link>
                    <span
                        v-if="canManage"
                        class="absolute top-1 right-1 flex gap-0.5 rounded-md border bg-background p-0.5 opacity-0 transition group-hover/room:opacity-100 focus-within:opacity-100"
                    >
                        <button
                            v-if="r.status === 'open'"
                            type="button"
                            class="rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                            :aria-label="`Close ${r.ref}: the work in it is done`"
                            title="Close: the work is done"
                            data-testid="room-close"
                            @click="setStatus(r, 'closed')"
                        >
                            <Check class="size-3.5" />
                        </button>
                        <button
                            v-else
                            type="button"
                            class="rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                            :aria-label="`Reopen ${r.ref}`"
                            title="Reopen"
                            data-testid="room-reopen"
                            @click="setStatus(r, 'open')"
                        >
                            <RotateCcw class="size-3.5" />
                        </button>
                        <button
                            type="button"
                            class="rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                            :aria-label="`Archive ${r.ref}`"
                            title="Archive: out of this list, kept in Settings"
                            data-testid="room-archive"
                            @click="setStatus(r, 'archived')"
                        >
                            <Archive class="size-3.5" />
                        </button>
                    </span>
                </div>
                <p
                    v-if="!myRooms.length"
                    class="px-4 pb-3 text-sm text-muted-foreground"
                >
                    The team's conversations show up here.
                </p>
                <p
                    v-else-if="!roomsIn(bucket).length"
                    class="px-4 pb-3 text-sm text-muted-foreground"
                >
                    None in this view.
                </p>
                </div>
            </div>

            <div v-if="has('work-items')" :style="at('work-items')">
                <header
                    class="flex flex-wrap items-center justify-between gap-x-2 gap-y-1 border-y px-4 py-2 text-sm"
                >
                    <button
                        type="button"
                        class="flex items-center gap-1 font-semibold whitespace-nowrap"
                        :aria-expanded="!collapsed['work-items']"
                        data-testid="section-toggle-work-items"
                        @click="toggle('work-items')"
                    >
                        <component
                            :is="
                                collapsed['work-items']
                                    ? ChevronRight
                                    : ChevronDown
                            "
                            class="size-3.5 text-muted-foreground"
                        />
                        Work items
                    </button>
                    <Link
                        v-if="selectedId"
                        :href="href({})"
                        preserve-scroll
                        class="text-xs text-muted-foreground underline hover:text-foreground"
                        data-testid="item-unselect"
                        >Unselect</Link
                    >
                    <button
                        v-if="clearable.length"
                        type="button"
                        class="text-xs text-muted-foreground hover:text-foreground"
                        :title="`Dismiss the ${clearable.length} items in this view`"
                        @click="clear"
                    >
                        Clear {{ clearable.length }}
                    </button>
                    <select
                        v-model="filter"
                        aria-label="Filter work items"
                        class="max-w-full min-w-0 rounded-md border bg-background px-1.5 py-0.5 text-xs text-muted-foreground"
                    >
                        <option value="active">
                            Active ({{ workItems.length - count('dismissed') }})
                        </option>
                        <option
                            v-for="status in STATUSES"
                            :key="status"
                            :value="status"
                        >
                            {{ status }} ({{ count(status) }})
                        </option>
                        <option value="all">
                            All ({{ workItems.length }})
                        </option>
                    </select>
                </header>
                <div v-show="!collapsed['work-items']">
                <p
                    v-if="!workItems.length"
                    class="p-4 text-sm text-muted-foreground"
                >
                    None yet. Create one from a conversation.
                </p>
                <p
                    v-else-if="!shown.length"
                    class="p-4 text-sm text-muted-foreground"
                >
                    No work items match this filter.
                </p>
                <template
                    v-for="({ item, heading }, index) in shown"
                    :key="item.id"
                >
                    <div
                        v-if="heading"
                        class="flex items-center justify-between border-b bg-muted/40 px-4 py-1 text-[11px] font-medium tracking-wider text-muted-foreground uppercase"
                    >
                        <span>{{ heading }}</span>
                        <button
                            v-if="index === 0"
                            type="button"
                            class="flex items-center gap-1 tracking-normal normal-case hover:text-foreground"
                            :title="
                                sort === 'newest'
                                    ? 'Newest first. Click for oldest first.'
                                    : 'Oldest first. Click for newest first.'
                            "
                            :aria-label="`Sort: ${sort} first`"
                            @click="toggleSort"
                        >
                            {{ sort === 'newest' ? 'Newest' : 'Oldest' }}
                            <ArrowDown
                                v-if="sort === 'newest'"
                                class="size-3"
                            />
                            <ArrowUp v-else class="size-3" />
                        </button>
                    </div>
                    <Link
                        :href="href({ item: item.id })"
                        preserve-scroll
                        class="flex flex-col gap-1.5 border-b px-4 py-3 text-sm hover:bg-muted @[20rem]:flex-row @[20rem]:items-start @[20rem]:justify-between @[20rem]:gap-2"
                        :class="{ 'bg-muted': item.id === selectedId }"
                    >
                        <span class="line-clamp-2 min-w-0"
                            ><span
                                class="mr-1.5 font-mono text-xs text-muted-foreground"
                                >#{{ item.id }}</span
                            >{{ item.title }}</span
                        >
                        <span
                            class="flex shrink-0 items-center gap-2 @[20rem]:gap-2"
                        >
                            <Badge variant="secondary">{{ item.status }}</Badge>
                            <span
                                class="text-xs text-muted-foreground @[20rem]:w-7 @[20rem]:text-right"
                                :title="item.created_at ?? ''"
                                >{{ ago(item.created_at) }}</span
                            >
                        </span>
                    </Link>
                </template>
                </div>
            </div>

            <div
                v-if="has('worktrees') && worktrees?.length"
                :style="{ order: sectionIndex('work-items') * 2 + 1 }"
            >
                <header
                    class="flex items-center justify-between gap-2 border-y px-4 py-2 text-sm"
                >
                    <button
                        type="button"
                        class="flex items-center gap-1 font-semibold"
                        :aria-expanded="!collapsed.worktrees"
                        data-testid="section-toggle-worktrees"
                        @click="toggle('worktrees')"
                    >
                        <component
                            :is="
                                collapsed.worktrees ? ChevronRight : ChevronDown
                            "
                            class="size-3.5 text-muted-foreground"
                        />
                        Worktrees
                    </button>
                    <span class="text-xs text-muted-foreground"
                        >each agent on its own branch</span
                    >
                </header>
                <ul
                    v-show="!collapsed.worktrees"
                    class="divide-y text-xs"
                    data-testid="worktrees"
                >
                    <li
                        v-for="w in worktrees"
                        :key="w.agent_id ?? 'checkout'"
                        class="space-y-0.5 px-4 py-2"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <span class="truncate font-medium">{{ w.name }}</span>
                            <button
                                v-if="w.files && w.handle"
                                type="button"
                                class="flex shrink-0 items-center gap-0.5 text-muted-foreground hover:text-foreground"
                                :aria-expanded="openTrees.includes(w.handle)"
                                :data-testid="`worktree-files-${w.handle}`"
                                @click="toggleTree(w.handle)"
                            >
                                {{ w.files }} files, +{{ w.insertions }} −{{
                                    w.deletions
                                }}
                                <component
                                    :is="
                                        openTrees.includes(w.handle)
                                            ? ChevronDown
                                            : ChevronRight
                                    "
                                    class="size-3"
                                />
                            </button>
                            <span
                                v-else-if="!w.made"
                                class="shrink-0 text-muted-foreground"
                                >not started</span
                            >
                        </div>
                        <code
                            v-if="w.branch"
                            class="block truncate text-muted-foreground"
                            :title="w.path ?? undefined"
                            >{{ w.branch }}</code
                        >
                        <p
                            v-if="w.kind === 'agent' && w.brought.length"
                            class="text-muted-foreground"
                            data-testid="worktree-brought"
                        >
                            <span
                                v-if="!w.own_commits && !w.uncommitted"
                                class="font-medium text-foreground"
                                >Nothing of its own:
                            </span>
                            Brought in from
                            {{
                                w.brought
                                    .map(
                                        (b) =>
                                            `${b.from} (${b.commits} ${b.commits === 1 ? 'commit' : 'commits'})`,
                                    )
                                    .join(', ')
                            }}<template v-if="w.own_commits || w.uncommitted"
                                >; its own: {{ w.own_commits }}
                                {{ w.own_commits === 1 ? 'commit' : 'commits'
                                }}<template v-if="w.uncommitted"
                                    >, {{ w.uncommitted }} uncommitted
                                    {{
                                        w.uncommitted === 1 ? 'file' : 'files'
                                    }}</template
                                ></template
                            >
                        </p>
                        <ul
                            v-if="w.handle && openTrees.includes(w.handle)"
                            class="space-y-0.5 py-1"
                        >
                            <li v-for="f in w.changed" :key="f.path">
                                <div
                                    class="flex w-full items-center justify-between gap-2"
                                >
                                    <button
                                        type="button"
                                        class="min-w-0 truncate text-left hover:text-foreground hover:underline"
                                        :class="{
                                            'font-medium text-foreground':
                                                openFile?.handle === w.handle &&
                                                openFile?.path === f.path,
                                        }"
                                        :title="`Open ${f.path}`"
                                        :data-testid="`worktree-file-${f.path}`"
                                        @click="
                                            openFile = {
                                                handle: w.handle,
                                                agent: w.name,
                                                path: f.path,
                                            }
                                        "
                                    >
                                        <code>{{ f.path }}</code>
                                    </button>
                                    <button
                                        type="button"
                                        class="shrink-0 text-muted-foreground hover:text-foreground"
                                        :aria-expanded="
                                            diffs[w.handle]?.path === f.path
                                        "
                                        title="Show the diff"
                                        @click="showDiff(w.handle, f.path)"
                                    >
                                        +{{ f.insertions }} −{{ f.deletions }}
                                    </button>
                                </div>
                                <div
                                    v-if="diffs[w.handle]?.path === f.path"
                                    class="mt-1 max-h-96 overflow-auto rounded border bg-muted/30 font-mono text-[11px] leading-4"
                                >
                                    <p
                                        v-if="diffs[w.handle].loading"
                                        class="px-2 py-1 text-muted-foreground"
                                    >
                                        Loading…
                                    </p>
                                    <div v-else class="w-max min-w-full">
                                        <div
                                            v-for="(line, i) in (
                                                diffs[w.handle].text ?? ''
                                            ).split('\n')"
                                            :key="i"
                                            class="px-2 whitespace-pre"
                                            :class="lineClass(line)"
                                            v-text="line || ' '"
                                        />
                                    </div>
                                </div>
                            </li>
                        </ul>
                        <a
                            v-if="w.url"
                            :href="w.url"
                            target="_blank"
                            rel="noopener"
                            class="block truncate text-primary underline-offset-2 hover:underline"
                            >{{ w.url }}</a
                        >
                        <a
                            v-if="w.pull_request"
                            :href="w.pull_request.url"
                            target="_blank"
                            rel="noopener"
                            class="block text-primary underline-offset-2 hover:underline"
                            >Pull request #{{ w.pull_request.number }}</a
                        >
                        <button
                            v-else-if="canManage && w.kind === 'agent' && w.made"
                            type="button"
                            class="text-primary underline-offset-2 hover:underline disabled:opacity-50"
                            :disabled="opening !== null"
                            :data-testid="`open-pull-request-${w.handle}`"
                            @click="openPullRequest(w)"
                        >
                            {{
                                opening === w.handle
                                    ? 'Opening pull request…'
                                    : 'Open pull request'
                            }}
                        </button>
                    </li>
                </ul>
            </div>

            <div
                v-if="has('worktrees') && pullRequests?.length"
                :style="{ order: sectionIndex('work-items') * 2 + 1 }"
            >
                <header
                    class="flex items-center justify-between gap-2 border-y px-4 py-2 text-sm"
                >
                    <button
                        type="button"
                        class="flex items-center gap-1 font-semibold"
                        :aria-expanded="!collapsed.pullRequests"
                        data-testid="section-toggle-pull-requests"
                        @click="toggle('pullRequests')"
                    >
                        <component
                            :is="
                                collapsed.pullRequests
                                    ? ChevronRight
                                    : ChevronDown
                            "
                            class="size-3.5 text-muted-foreground"
                        />
                        Pull Requests
                    </button>
                    <span class="text-xs text-muted-foreground"
                        >waiting for your review</span
                    >
                </header>
                <ul
                    v-show="!collapsed.pullRequests"
                    class="divide-y text-xs"
                    data-testid="pull-requests"
                >
                    <li
                        v-for="pr in pullRequests"
                        :key="pr.number"
                        class="space-y-1 px-4 py-2"
                    >
                        <button
                            type="button"
                            class="flex w-full items-start justify-between gap-2 text-left"
                            :aria-expanded="openPrs.includes(pr.number)"
                            @click="togglePr(pr.number)"
                        >
                            <span class="min-w-0">
                                <span class="text-muted-foreground"
                                    >#{{ pr.number }}</span
                                >
                                <span class="font-medium"> {{ pr.title }}</span>
                            </span>
                            <span class="shrink-0 text-muted-foreground"
                                >{{ pr.files.length }} files, +{{
                                    pr.insertions
                                }}
                                −{{ pr.deletions }}</span
                            >
                        </button>
                        <div class="flex flex-wrap items-center gap-1">
                            <Badge v-if="pr.draft" variant="outline"
                                >draft</Badge
                            >
                            <Badge
                                v-if="pr.review && reviewLabel[pr.review]"
                                :variant="
                                    pr.review === 'CHANGES_REQUESTED'
                                        ? 'destructive'
                                        : 'secondary'
                                "
                                >{{ reviewLabel[pr.review] }}</Badge
                            >
                            <Badge
                                v-if="pr.checks"
                                :variant="
                                    pr.checks === 'failing'
                                        ? 'destructive'
                                        : 'secondary'
                                "
                                >checks {{ pr.checks }}</Badge
                            >
                            <code class="truncate text-muted-foreground"
                                >{{ pr.handle }} → {{ pr.base }}</code
                            >
                        </div>
                        <ul
                            v-if="openPrs.includes(pr.number)"
                            class="space-y-0.5 pt-1"
                        >
                            <li v-for="f in pr.files" :key="f.path">
                                <a
                                    :href="f.url"
                                    target="_blank"
                                    rel="noopener"
                                    class="underline-offset-2 hover:underline"
                                    ><code>{{ f.path }}</code></a
                                >
                                <span class="text-muted-foreground">
                                    +{{ f.insertions }} −{{ f.deletions }}</span
                                >
                            </li>
                        </ul>
                        <a
                            :href="pr.url"
                            target="_blank"
                            rel="noopener"
                            class="block text-primary underline-offset-2 hover:underline"
                            >Review on GitHub</a
                        >
                    </li>
                </ul>
            </div>

            <div v-if="has('work-items') && copy?.files.length" :style="{ order: sectionIndex('work-items') * 2 + 1 }">
                <header
                    class="flex items-center justify-between gap-2 border-y px-4 py-2 text-sm"
                >
                    <span class="font-semibold">Factory's copy</span>
                    <span class="text-xs text-muted-foreground"
                        >{{ copy.files.length }} files, +{{
                            copy.insertions
                        }}
                        −{{ copy.deletions }}</span
                    >
                </header>
                <div
                    class="space-y-2 px-4 py-3 text-xs"
                    data-testid="copy-changes"
                >
                    <p class="text-muted-foreground">
                        Agents changed these files in the factory's own copy,
                        not in your folder. They are not committed yet.
                    </p>
                    <ul class="space-y-0.5">
                        <li v-for="f in copy.files" :key="f.path">
                            <code>{{ f.path }}</code>
                            <span class="text-muted-foreground">
                                +{{ f.insertions }} −{{ f.deletions }}</span
                            >
                        </li>
                    </ul>
                    <p>
                        To bring them into your checkout, run
                        <code>factory pull copy</code> there. They land staged
                        on a new branch for you to look over and commit.
                    </p>
                </div>
            </div>
        </div>
    </section>
</template>
