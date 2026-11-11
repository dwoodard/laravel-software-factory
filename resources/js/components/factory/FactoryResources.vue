<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Badge } from '@/components/ui/badge';
import type { WorkItemSummary } from '@/types/factory';

defineProps<{
    base: string;
    workItems: WorkItemSummary[];
    selectedId: number | null;
    conversationId: string | null;
}>();

const href = (base: string, id: number | null, conversationId: string | null) => {
    const query = new URLSearchParams();
    if (conversationId) query.set('conversation', conversationId);
    if (id) query.set('item', String(id));
    const q = query.toString();
    return q ? `${base}?${q}` : base;
};
</script>

<template>
    <section class="flex min-h-0 flex-col border-r" aria-label="Resources">
        <header class="border-b px-4 py-3 text-sm font-semibold">Work items</header>
        <div class="min-h-0 flex-1 overflow-y-auto">
            <p v-if="!workItems.length" class="p-4 text-sm text-muted-foreground">
                None yet. Create one from a conversation.
            </p>
            <Link
                v-for="item in workItems"
                :key="item.id"
                :href="href(base, item.id, conversationId)"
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
