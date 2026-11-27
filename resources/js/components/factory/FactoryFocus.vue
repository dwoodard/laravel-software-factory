<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { toast } from 'vue-sonner';
import { Badge } from '@/components/ui/badge';
import NavBar from '@/components/factory/NavBar.vue';
import MarkdownContent from '@/components/factory/MarkdownContent.vue';
import WorkItemReview from '@/components/factory/WorkItemReview.vue';
import WorkItemSpec from '@/components/factory/WorkItemSpec.vue';
import { Button } from '@/components/ui/button';
import { confirmAction } from '@/composables/useConfirm';
import { ago } from '@/lib/time';
import { buildFrameHtml, isFrameEscape, parseFrameMessage } from '@/lib/frame';
import { plainTitle, renderMarkdown } from '@/lib/markdown';
import type {
    AgentSummary,
    FactorySummary,
    RoomSummary,
    PageView,
    SelectedItem,
    TeamMember,
    WorkItemSummary,
} from '@/types/factory';

const props = defineProps<{
    base: string;
    factory: FactorySummary;
    agent: AgentSummary | null;
    workItems: WorkItemSummary[];
    rooms: RoomSummary[];
    canManage?: boolean;
    item: SelectedItem | null;
    page: PageView | null;
    team?: TeamMember[];
    conversationId?: string | null;
    busy?: boolean;
}>();

// Starters for a factory with nothing in it yet. Each is a message the open agent can act on with the tools it has.
const starters = computed(() => {
    const members = (props.team ?? []).filter((m) => m.role !== 'lead');
    if (props.agent?.role !== 'lead') {
        return [
            'What is your focus?',
            'Write a page that maps this codebase: main folders, languages and entry points',
            'List the pages you have written and say what each is for',
        ];
    }
    if (!members.length) {
        return [
            'Look at this project and suggest three team members with a lane each',
            'Add an inspector who reads this project and explains what is there',
        ];
    }

    if (props.factory.template === 'dev-team') {
        return [
            'Read this project and propose the three most useful things to work on next',
            'Ask the Developer to make one small improvement you suggest, then the Tester to run the tests and the Reviewer to review it',
        ];
    }

    return [
        'What can each member of the team do?',
        members.length > 1
            ? `Ask ${members[0].name} and ${members[1].name} for a one-page summary of their specialty`
            : `Ask ${members[0].name} for a one-page summary of its specialty`,
    ];
});
const pagesMade = computed(
    () => (props.team ?? []).find((m) => m.current)?.pages ?? 0,
);
const isEmpty = computed(() =>
    props.agent?.role === 'lead' ? !props.rooms.length : pagesMade.value === 0,
);

// A starter goes to the open conversation, or opens one and sends its first message.
const startWith = (message: string) => {
    if (props.busy) return;
    const done = {
        preserveScroll: true,
        onError: (e: Record<string, string>) =>
            toast.error(String(Object.values(e)[0] ?? 'Could not send that.')),
    };
    if (props.conversationId)
        router.post(
            `${props.base}/conversations/${props.conversationId}/messages`,
            { message },
            done,
        );
    else router.post(`${props.base}/conversations`, { message }, done);
};

const emit = defineEmits<{ 'page-send': [message: string, pageId: number] }>();

const run = () => {
    if (props.item)
        router.post(
            `${props.base}/work-items/${props.item.id}/run`,
            {},
            { preserveScroll: true },
        );
};

// Set the item aside without running it. The record keeps it, the list does not.
const dismiss = async () => {
    if (!props.item) return;
    const ok = await confirmAction({
        title: `Dismiss "${plainTitle(props.item.title)}"?`,
        description: 'It leaves the list without being run.',
        confirmLabel: 'Dismiss',
    });
    if (ok)
        router.post(
            `${props.base}/work-items/${props.item.id}/dismiss`,
            {},
            {
                preserveScroll: true,
                onError: (e) =>
                    toast.error(
                        e.dismiss ?? 'Could not dismiss this work item.',
                    ),
            },
        );
};

const removeItem = async () => {
    if (!props.item) return;
    const ok = await confirmAction({
        title: `Delete "${plainTitle(props.item.title)}"?`,
        description:
            'This permanently deletes the work item with its runs and results. It cannot be undone.',
        confirmLabel: 'Delete work item',
        destructive: true,
    });
    if (ok)
        router.delete(`${props.base}/work-items/${props.item.id}`, {
            onSuccess: () => toast.success('Work item deleted.'),
            onError: (e) =>
                toast.error(e.delete ?? 'Could not delete this work item.'),
        });
};

// A page an agent wrote without reading a file or another page first.
const unchecked = computed(
    () =>
        !!props.page?.evidence &&
        props.page.evidence.files_read +
            props.page.evidence.searches +
            props.page.evidence.pages_read ===
            0,
);

const frame = ref<HTMLIFrameElement>();
const editing = ref(false);
const draft = ref({ title: '', html: '' });

const doc = computed(() => {
    if (!props.page || props.page.kind !== 'page') return null;
    const style = getComputedStyle(document.body);
    // A page is HTML, or Markdown when it does not start with a tag.
    const source = props.page.html;
    const body = source.trimStart().startsWith('<')
        ? source
        : renderMarkdown(source);
    return buildFrameHtml(body, {
        fg: style.color,
        accent: style.color,
        bg: style.backgroundColor,
    });
});

// Only the sandboxed frame's own window can send. What it says is untrusted input to the agent.
function onMessage(e: MessageEvent) {
    if (!props.page || e.source !== frame.value?.contentWindow) return;
    if (isFrameEscape(e.data)) return frame.value?.blur();
    const message = parseFrameMessage(e.data);
    if (message) emit('page-send', message, props.page.id);
}
onMounted(() => window.addEventListener('message', onMessage));
onBeforeUnmount(() => window.removeEventListener('message', onMessage));

const edit = () => {
    if (!props.page) return;
    draft.value = { title: props.page.title, html: props.page.html };
    editing.value = true;
};
const save = () => {
    if (!props.page) return;
    router.patch(`${props.base}/pages/${props.page.id}`, draft.value, {
        preserveScroll: true,
        onSuccess: () => (editing.value = false),
    });
};
const remove = async () => {
    if (!props.page) return;
    const ok = await confirmAction({
        title: `Delete "${props.page.title}"?`,
        description: 'This cannot be undone.',
        confirmLabel: 'Delete',
        destructive: true,
    });
    if (ok) router.delete(`${props.base}/pages/${props.page.id}`);
};

const duration = (seconds: number) =>
    seconds < 60
        ? `${seconds} sec`
        : `${Math.floor(seconds / 60)} min ${seconds % 60} sec`;
// Where a work item came from, in a few words above its title: who made it, and how when no one is named.
const sourceLabel = computed(() => {
    const by = props.item?.origin?.by;
    const source = props.item?.spec?.source ?? '';
    if (by && source !== 'cron')
        return `${source === 'agent' ? 'Created' : 'Asked'} by ${by}${source === 'cli' ? ' from the CLI' : ''}`;

    return (
        {
            person: 'Asked in the client',
            cli: 'Asked from the CLI',
            agent: 'Created by an agent',
            cron: 'From a scheduled job',
        }[source] ?? null
    );
});
// The conversation it came out of: the team conversation when there is one, so the link opens where everyone said it.
const originLink = computed(() => {
    const item = props.item;
    if (!item?.conversation_id) return null;
    const room = item.origin?.room;

    return room
        ? { href: `${props.base}?open=${room.ref}&item=${item.id}`, label: `${room.ref} ${room.title}` }
        : {
              href: `${props.base}?conversation=${item.conversation_id}&item=${item.id}`,
              label: item.origin?.conversation_title ?? 'a conversation',
          };
});
const time = (value: string | null) =>
    value ? new Date(value).toLocaleString() : '';
</script>

<template>
    <section class="flex min-h-0 flex-col" aria-label="Focus">
        <template v-if="page">
            <header
                class="flex items-center justify-between gap-3 border-b px-4 py-2 text-sm"
            >
                <NavBar bar="focus" class="min-w-0 flex-1">
                    <template #title>
                        <span
                            class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1"
                        >
                            <strong>{{ page.title }}</strong>
                            <span class="text-xs text-muted-foreground"
                                >edited by {{ page.updated_by }}</span
                            >
                            <span
                                v-if="page.evidence"
                                class="rounded border px-1.5 py-0.5 text-[11px]"
                                :class="
                                    unchecked
                                        ? 'border-amber-500/60 text-amber-700 dark:text-amber-400'
                                        : 'text-muted-foreground'
                                "
                                :title="
                                    page.evidence.files.length
                                        ? `Files read: ${page.evidence.files.join(', ')}`
                                        : 'Taken from the record of the agent\'s tool calls in the turn that wrote this page.'
                                "
                                data-testid="page-evidence"
                                >{{ page.evidence.summary }}</span
                            >
                        </span>
                    </template>
                </NavBar>
                <span class="flex gap-2">
                    <Button
                        size="sm"
                        variant="outline"
                        @click="editing ? (editing = false) : edit()"
                        >{{ editing ? 'Preview' : 'Edit' }}</Button
                    >
                    <Button size="sm" variant="ghost" @click="remove"
                        >Delete</Button
                    >
                </span>
            </header>
            <form
                v-if="editing"
                class="flex min-h-0 flex-1 flex-col gap-2 p-4"
                @submit.prevent="save"
            >
                <input
                    v-model="draft.title"
                    class="rounded-md border bg-background px-2 py-1 text-sm"
                    aria-label="Page title"
                />
                <textarea
                    v-model="draft.html"
                    class="min-h-0 flex-1 rounded-md border bg-background p-2 font-mono text-xs"
                    aria-label="Page HTML"
                />
                <div><Button type="submit" size="sm">Save</Button></div>
            </form>
            <iframe
                v-else-if="doc"
                ref="frame"
                :key="page.id + page.html.length"
                sandbox="allow-scripts"
                :srcdoc="doc"
                title="Page"
                class="min-h-0 w-full flex-1 border-0"
            />
            <p v-else class="p-6 text-sm text-muted-foreground">
                This is a folder. Open a page inside it.
            </p>
        </template>
        <div v-else-if="item" class="min-h-0 flex-1 overflow-y-auto p-6">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <p
                        class="mb-1 flex items-center gap-1.5 text-xs text-muted-foreground"
                    >
                        <span class="font-medium tracking-wide uppercase"
                            >Work item</span
                        >
                        <span
                            class="font-mono"
                            :title="`The number the CLI and the API use for it, as in factory spec ${item.id}`"
                            >#{{ item.id }}</span
                        >
                        <template v-if="sourceLabel">
                            <span aria-hidden="true">·</span>
                            <span>{{ sourceLabel }}</span>
                        </template>
                    </p>
                    <h2 class="text-lg font-semibold">
                        {{ plainTitle(item.title) }}
                    </h2>
                    <Badge variant="secondary" class="mt-1">{{
                        item.status
                    }}</Badge>
                    <span
                        v-if="item.created_at"
                        class="ml-2 text-xs text-muted-foreground"
                        :title="time(item.created_at)"
                    >
                        created
                        {{
                            ago(item.created_at) === 'now'
                                ? 'just now'
                                : `${ago(item.created_at)} ago`
                        }}
                    </span>
                    <span
                        v-if="originLink"
                        class="ml-2 text-xs text-muted-foreground"
                        >in
                        <Link
                            :href="originLink.href"
                            class="underline hover:text-foreground"
                            data-testid="item-origin"
                            >{{ originLink.label }}</Link
                        ></span
                    >
                </div>
                <div class="flex gap-2">
                    <Button v-if="canManage" variant="ghost" @click="removeItem"
                        >Delete</Button
                    >
                    <Button variant="outline" @click="dismiss">Dismiss</Button>
                    <Button :disabled="!agent" @click="run">Run</Button>
                </div>
            </div>
            <MarkdownContent
                v-if="item.description"
                :source="item.description"
                class="mt-4 text-sm"
            />
            <WorkItemReview
                v-if="item.changeSet"
                :key="`review-${item.changeSet.id}`"
                :base="base"
                :item-id="item.id"
                :set="item.changeSet"
                :can-manage="canManage"
            />
            <WorkItemSpec
                :key="item.id"
                :base="base"
                :item-id="item.id"
                :spec="item.spec"
                :can-manage="canManage"
            />

            <h3 class="mt-8 mb-2 text-sm font-semibold">Runs</h3>
            <p v-if="!item.runs.length" class="text-sm text-muted-foreground">
                Not run yet.
            </p>
            <article
                v-for="r in item.runs"
                :key="r.id"
                class="mb-4 rounded-lg border p-4"
            >
                <header class="flex items-center justify-between text-sm">
                    <span class="font-medium"
                        >Run {{ r.id
                        }}<span v-if="r.agent" class="text-muted-foreground">
                            · {{ r.agent }}</span
                        ></span
                    >
                    <Badge variant="secondary">{{ r.status }}</Badge>
                </header>
                <p class="mt-1 text-xs text-muted-foreground">
                    {{ time(r.started_at)
                    }}<span v-if="r.finished_at">
                        to {{ time(r.finished_at) }}</span
                    >
                </p>
                <div
                    v-for="s in r.steps"
                    :key="s.key"
                    class="mt-3 border-t pt-3 text-sm"
                >
                    <div class="text-xs text-muted-foreground">
                        {{ s.type }} step · {{ s.status }}
                        <template v-if="typeof s.seconds === 'number'">
                            · run time {{ duration(s.seconds) }}</template
                        ><template v-if="s.runtime">
                            · {{ s.runtime }} ·
                            {{ s.model ?? 'default model' }}</template
                        >
                    </div>
                    <MarkdownContent
                        v-if="s.output"
                        :source="s.output"
                        class="mt-2"
                    />
                    <p v-if="s.error" class="mt-2 text-destructive">
                        {{ s.error }}
                    </p>
                </div>
            </article>
        </div>

        <div v-else class="flex-1 overflow-y-auto p-6">
            <h2 class="text-lg font-semibold">{{ factory.name }}</h2>
            <p class="text-sm text-muted-foreground">
                {{ factory.project }} · {{ factory.lifecycle }} ·
                {{ factory.status }}
            </p>
            <p v-if="factory.mission" class="mt-4 text-sm">
                {{ factory.mission }}
            </p>
            <dl
                v-if="agent"
                class="mt-6 grid max-w-md grid-cols-[8rem_1fr] gap-y-1 text-sm"
            >
                <dt class="text-muted-foreground">Agent</dt>
                <dd>
                    {{ agent.name }}
                    <span class="text-muted-foreground"
                        >·
                        {{
                            agent.role === 'lead' ? 'team lead' : agent.handle
                        }}</span
                    >
                </dd>
                <dt v-if="agent.lane" class="text-muted-foreground">Lane</dt>
                <dd v-if="agent.lane">{{ agent.lane }}</dd>
                <dt class="text-muted-foreground">Runtime</dt>
                <dd>{{ agent.runtime }}</dd>
                <dt class="text-muted-foreground">Model</dt>
                <dd>{{ agent.provider }} {{ agent.model }}</dd>
                <dt class="text-muted-foreground">Work items</dt>
                <dd>{{ workItems.length }}</dd>
            </dl>
            <p v-else class="mt-6 text-sm text-destructive">
                This factory has no agent yet.
            </p>

            <div
                v-if="agent && isEmpty"
                class="mx-auto mt-10 max-w-md text-center"
                data-testid="empty-state"
            >
                <h3 class="text-base font-semibold">
                    {{
                        agent.role === 'lead'
                            ? `Ask ${agent.name} to get the team working.`
                            : 'No pages yet'
                    }}
                </h3>
                <p class="mt-2 text-sm text-muted-foreground">
                    {{
                        agent.role === 'lead'
                            ? 'The lead passes work to the members in team conversations. Each one shows up in the list on the left.'
                            : agent.lane
                              ? `${agent.name} has made no pages yet. Its pages show up here and on its team card.`
                              : `${agent.name} is a blank member with no lane yet. Ask it what it should own, or give it a lane in Settings.`
                    }}
                </p>
                <div class="mt-4 flex flex-col items-center gap-2">
                    <button
                        v-for="s in starters"
                        :key="s"
                        type="button"
                        class="max-w-full rounded-md border px-3 py-1.5 text-sm hover:bg-muted disabled:opacity-50"
                        :disabled="busy"
                        @click="startWith(s)"
                    >
                        {{ s }}
                    </button>
                </div>
            </div>
            <p class="mt-8 text-sm text-muted-foreground">
                Select a work item on the left, or talk to
                {{ agent?.name ?? 'the agent' }} on the right. Press ` to switch
                agents.
            </p>
        </div>
    </section>
</template>
