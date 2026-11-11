<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { useEcho } from '@laravel/echo-vue';
import { useEventListener, useIntervalFn } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import CommandPalette from '@/components/factory/CommandPalette.vue';
import ContextBar from '@/components/factory/ContextBar.vue';
import FactoryAgent from '@/components/factory/FactoryAgent.vue';
import FactoryFocus from '@/components/factory/FactoryFocus.vue';
import FactoryResources from '@/components/factory/FactoryResources.vue';
import PaneResizer from '@/components/factory/PaneResizer.vue';
import SettingsDialog from '@/components/factory/SettingsDialog.vue';
import { SETTINGS_KEYS, useFactoryLayout } from '@/composables/useFactoryLayout';
import type { SettingsTab } from '@/composables/useFactoryLayout';
import type { Command } from '@/lib/palette';
import type {
    ActivityView,
    AgentSummary,
    ApprovalView,
    ContextInfo,
    Conversation,
    ConversationSummary,
    CronView,
    FactorySummary,
    PageNode,
    PageView,
    SelectedItem,
    SettingsPayload,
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
    can: { manage: boolean };
    conversations: ConversationSummary[];
    conversation: Conversation | null;
    workItems: WorkItemSummary[];
    selectedItem: SelectedItem | null;
    pages: PageNode[];
    page: PageView | null;
    pendingApprovals: number;
    context: ContextInfo | null;
    settings?: SettingsPayload;
    approvals?: ApprovalView[];
    activity?: ActivityView[];
    cron?: CronView[];
    active: boolean;
}>();

const { panels, sizes, settingsOpen, settingsTab, resize, reset, openSettings } = useFactoryLayout();

const base = computed(() => `/factories/${props.factory.uuid}`);
const errors = computed(() => usePage().props.errors as Record<string, string>);

const columns = computed(() => {
    const parts: string[] = [];
    if (panels.value.list) parts.push(`${sizes.value.list}px`, '4px');
    parts.push('minmax(0,1fr)');
    if (panels.value.agent) parts.push('4px', `${sizes.value.agent}px`);
    return panels.value.focus ? parts.join(' ') : parts.filter((p) => p !== 'minmax(0,1fr)').join(' ') + ' minmax(0,1fr)';
});

// What the page needs again after something changed. Settings data is loaded only while the dialog is open.
const liveProps = () => [
    'conversations', 'conversation', 'workItems', 'selectedItem', 'pages', 'page', 'pendingApprovals', 'context', 'active',
    ...(settingsOpen.value ? ['settings', 'approvals', 'activity', 'cron'] : []),
];
const refresh = () => router.reload({ only: liveProps() });

// Live updates arrive over Reverb and only trigger a refetch. Polling runs while work is active as a fallback.
useEcho(`factory.${props.factory.uuid}`, '.factory.updated', refresh);
const { pause, resume } = useIntervalFn(refresh, 3000, { immediate: false });
watch(() => props.active, (active) => (active ? resume() : pause()), { immediate: true });
watch(settingsOpen, (open) => open && refresh());

const paletteOpen = ref(false);

const cid = () => (props.conversation ? { conversation: props.conversation.id } : {});

const commands = computed<Command[]>(() => {
    const list: Command[] = [];
    const settings: [SettingsTab, string, string][] = [
        ['agent', 'Agent and prompt', 'S'], ['model', 'Model', 'M'], ['context', 'Context', 'C'], ['tools', 'Tools', 'T'],
        ['cron', 'Cron jobs', 'R'], ['approvals', 'Approvals', 'A'], ['activity', 'Activity log', 'O'], ['hotkeys', 'Hotkeys', '?'],
    ];

    list.push({ id: 'conv:new', group: 'Conversation', label: 'New conversation', run: () => router.post(`${base.value}/conversations`) });
    for (const c of props.conversations) {
        list.push({ id: `conv:${c.id}`, group: 'Conversation', label: c.title, run: () => router.get(base.value, { conversation: c.id }) });
    }
    props.pages.filter((p) => p.kind === 'page').forEach((p, i) => {
        list.push({ id: `page:${p.id}`, group: 'Page', label: p.title, hint: i < 9 ? String(i + 1) : undefined, run: () => router.get(base.value, { page: p.id, ...cid() }) });
    });
    list.push({ id: 'page:new', group: 'Page', label: 'New page', run: () => router.post(`${base.value}/pages`, { title: 'Untitled page', kind: 'page' }) });
    for (const w of props.workItems) {
        list.push({ id: `item:${w.id}`, group: 'Work item', label: w.title, hint: w.status, run: () => router.get(base.value, { item: w.id, ...cid() }) });
    }
    if (props.selectedItem) {
        const id = props.selectedItem.id;
        list.push({ id: 'item:run', group: 'Work item', label: `Run "${props.selectedItem.title}"`, run: () => router.post(`${base.value}/work-items/${id}/run`, {}, { preserveScroll: true }) });
    }
    if (props.page || props.selectedItem) {
        list.push({ id: 'close', group: 'View', label: 'Close the open page or work item', hint: "'", run: () => router.get(base.value, cid()) });
    }
    for (const [tab, label, hint] of settings) list.push({ id: `settings:${tab}`, group: 'Settings', label, hint, run: () => openSettings(tab) });
    list.push({ id: 'theme', group: 'Settings', label: 'Theme and appearance', run: () => router.get('/settings/appearance') });
    list.push({ id: 'pane:list', group: 'View', label: 'Toggle the resources pane', hint: '[', run: () => (panels.value.list = !panels.value.list) });
    list.push({ id: 'pane:focus', group: 'View', label: 'Toggle the focus pane', hint: '\\', run: () => (panels.value.focus = !panels.value.focus) });
    list.push({ id: 'pane:agent', group: 'View', label: 'Toggle the agent pane', hint: ']', run: () => (panels.value.agent = !panels.value.agent) });
    list.push({ id: 'factories', group: 'Go to', label: 'All factories', run: () => router.get('/factories') });
    list.push({ id: 'dashboard', group: 'Go to', label: 'Dashboard', run: () => router.get('/dashboard') });

    return list;
});

function pageSend(message: string, pageId: number) {
    if (!props.conversation) return;
    router.post(`${base.value}/pages/${pageId}/send`, { message, conversation: props.conversation.id }, { preserveScroll: true });
}

useEventListener(window, 'keydown', (e: KeyboardEvent) => {
    // Cmd+K opens the command palette from anywhere, including while typing.
    if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        paletteOpen.value = !paletteOpen.value;
        return;
    }

    // Cmd+, (Ctrl+, elsewhere) opens settings from anywhere, including while typing.
    if ((e.metaKey || e.ctrlKey) && e.key === ',') {
        e.preventDefault();
        return openSettings();
    }

    const el = e.target as HTMLElement;
    const typing = ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName);

    if (e.key === 'Escape' && typing) return el.blur();
    if (typing || e.metaKey || e.ctrlKey || e.altKey || el.isContentEditable) return;

    const tab = SETTINGS_KEYS[e.key.toLowerCase()];
    if (tab && (!e.shiftKey || e.key === '?')) {
        e.preventDefault();
        return openSettings(tab);
    }
    if (settingsOpen.value) return;

    if (e.key === '[') panels.value.list = !panels.value.list;
    else if (e.key === '\\') panels.value.focus = !panels.value.focus;
    else if (e.key === ']') panels.value.agent = !panels.value.agent;
    else if (e.key === ',') openSettings();
    else if (e.key === "'") router.get(base.value, props.conversation ? { conversation: props.conversation.id } : {});
    else if (e.key === '/') document.getElementById('message-box')?.focus();
    else if (/^[1-9]$/.test(e.key)) {
        const target = props.pages.filter((p) => p.kind === 'page')[Number(e.key) - 1];
        if (target) router.get(base.value, { page: target.id, ...(props.conversation ? { conversation: props.conversation.id } : {}) });
        else return;
    } else return;

    e.preventDefault();
});
</script>

<template>
    <Head :title="factory.name" />

    <div class="flex h-[calc(100svh-4.5rem)] flex-col border-t">
        <div class="flex items-center justify-between gap-3 border-b px-4 py-1 text-xs text-muted-foreground">
            <span>{{ factory.name }} · {{ factory.project }}</span>
            <span class="flex items-center gap-3">
                <span v-if="pendingApprovals" class="text-amber-600">{{ pendingApprovals }} approval{{ pendingApprovals > 1 ? 's' : '' }} waiting</span>
                <button class="underline" @click="paletteOpen = true">Commands (⌘K)</button>
                <button class="underline" @click="openSettings()">Settings (⌘,)</button>
            </span>
        </div>
        <ContextBar v-if="context && context.bar === 'full'" :context="context" class="border-b" />

        <div class="grid min-h-0 flex-1" :style="{ gridTemplateColumns: columns }">
            <template v-if="panels.list">
                <FactoryResources
                    :base="base"
                    :work-items="workItems"
                    :pages="pages"
                    :selected-id="selectedItem?.id ?? null"
                    :selected-page-id="page?.id ?? null"
                    :conversation-id="conversation?.id ?? null"
                />
                <PaneResizer @move="resize('list', $event)" @reset="reset('list')" />
            </template>
            <FactoryFocus v-if="panels.focus" :base="base" :factory="factory" :agent="agent" :work-items="workItems" :item="selectedItem" :page="page" @page-send="pageSend" />
            <div v-else />
            <template v-if="panels.agent">
                <PaneResizer @move="resize('agent', -$event)" @reset="reset('agent')" />
                <FactoryAgent :base="base" :agent="agent" :conversations="conversations" :conversation="conversation" :errors="errors" :context="context" />
            </template>
        </div>
    </div>

    <CommandPalette v-model:open="paletteOpen" :commands="commands" />

    <SettingsDialog
        v-model:open="settingsOpen"
        v-model:tab="settingsTab"
        :base="base"
        :can-manage="can.manage"
        :settings="settings"
        :approvals="approvals"
        :activity="activity"
        :cron="cron"
        :errors="errors"
        @refresh="refresh"
    />
</template>
