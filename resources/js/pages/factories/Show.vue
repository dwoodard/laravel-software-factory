<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { useEcho } from '@laravel/echo-vue';
import { useEventListener, useIntervalFn } from '@vueuse/core';
import { computed, watch } from 'vue';
import ContextBar from '@/components/factory/ContextBar.vue';
import FactoryAgent from '@/components/factory/FactoryAgent.vue';
import FactoryFocus from '@/components/factory/FactoryFocus.vue';
import FactoryResources from '@/components/factory/FactoryResources.vue';
import PaneResizer from '@/components/factory/PaneResizer.vue';
import SettingsDialog from '@/components/factory/SettingsDialog.vue';
import { SETTINGS_KEYS, useFactoryLayout } from '@/composables/useFactoryLayout';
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

function pageSend(message: string, pageId: number) {
    if (!props.conversation) return;
    router.post(`${base.value}/pages/${pageId}/send`, { message, conversation: props.conversation.id }, { preserveScroll: true });
}

useEventListener(window, 'keydown', (e: KeyboardEvent) => {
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
