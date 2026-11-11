<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import PageTree from '@/components/factory/PageTree.vue';
import { Badge } from '@/components/ui/badge';
import type { PageNode, WorkItemSummary } from '@/types/factory';

const props = defineProps<{
    base: string;
    workItems: WorkItemSummary[];
    pages: PageNode[];
    selectedId: number | null;
    selectedPageId: number | null;
    conversationId: string | null;
}>();

const href = (extra: Record<string, string | number | null>) => {
    const query = new URLSearchParams();
    if (props.conversationId) query.set('conversation', props.conversationId);
    for (const [key, value] of Object.entries(extra)) if (value) query.set(key, String(value));
    const q = query.toString();
    return q ? `${props.base}?${q}` : props.base;
};
</script>

<template>
    <section class="flex min-h-0 flex-col" aria-label="Resources">
        <div class="min-h-0 flex-1 overflow-y-auto">
            <PageTree :base="base" :pages="pages" :selected-page-id="selectedPageId" :conversation-id="conversationId" />

            <header class="border-y px-4 py-2 text-sm font-semibold">Work items</header>
            <p v-if="!workItems.length" class="p-4 text-sm text-muted-foreground">None yet. Create one from a conversation.</p>
            <Link
                v-for="item in workItems"
                :key="item.id"
                :href="href({ item: item.id })"
                preserve-scroll
                class="flex items-start justify-between gap-2 border-b px-4 py-3 text-sm hover:bg-muted"
                :class="{ 'bg-muted': item.id === selectedId }"
            >
                <span class="line-clamp-2">{{ item.title }}</span>
                <Badge variant="secondary">{{ item.status }}</Badge>
            </Link>
        </div>
    </section>
</template>
