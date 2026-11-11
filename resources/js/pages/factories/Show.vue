<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { useIntervalFn } from '@vueuse/core';
import { computed, watch } from 'vue';
import FactoryAgent from '@/components/factory/FactoryAgent.vue';
import FactoryFocus from '@/components/factory/FactoryFocus.vue';
import FactoryResources from '@/components/factory/FactoryResources.vue';
import type {
    AgentSummary,
    Conversation,
    ConversationSummary,
    FactorySummary,
    SelectedItem,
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
    conversations: ConversationSummary[];
    conversation: Conversation | null;
    workItems: WorkItemSummary[];
    selectedItem: SelectedItem | null;
    active: boolean;
}>();

const base = computed(() => `/factories/${props.factory.uuid}`);
const errors = computed(() => usePage().props.errors as Record<string, string>);

// Polling only while something is running. The server state is the source of truth.
const { pause, resume } = useIntervalFn(
    () =>
        router.reload({
            only: ['conversations', 'conversation', 'workItems', 'selectedItem', 'active'],
        }),
    3000,
    { immediate: false },
);

watch(() => props.active, (active) => (active ? resume() : pause()), { immediate: true });
</script>

<template>
    <Head :title="factory.name" />

    <div class="grid h-[calc(100svh-4.5rem)] grid-cols-[17rem_minmax(0,1fr)_26rem] border-t">
        <FactoryResources
            :base="base"
            :work-items="workItems"
            :selected-id="selectedItem?.id ?? null"
            :conversation-id="conversation?.id ?? null"
        />
        <FactoryFocus :base="base" :factory="factory" :agent="agent" :work-items="workItems" :item="selectedItem" />
        <FactoryAgent :base="base" :agent="agent" :conversations="conversations" :conversation="conversation" :errors="errors" />
    </div>
</template>
