<script setup lang="ts">
import { ArrowDown, ArrowUp } from '@lucide/vue';
import { Link, router } from '@inertiajs/vue3';
import { useStorage } from '@vueuse/core';
import { computed } from 'vue';
import { toast } from 'vue-sonner';
import PageTree from '@/components/factory/PageTree.vue';
import { Badge } from '@/components/ui/badge';
import { confirmAction } from '@/composables/useConfirm';
import { ago } from '@/lib/time';
import type { PageNode, WorkItemSummary } from '@/types/factory';

const props = defineProps<{
    base: string;
    workItems: WorkItemSummary[];
    pages: PageNode[];
    selectedId: number | null;
    selectedPageId: number | null;
    conversationId: string | null;
}>();

// A person's view of the list, remembered in this browser. "active" is everything not dismissed.
const filter = useStorage('factory.workFilter', 'active');
const STATUSES = ['pending', 'running', 'completed', 'failed', 'dismissed'];
const count = (status: string) => props.workItems.filter((w) => w.status === status).length;
// Newest first, with a heading where the time range changes: Today, Yesterday, This week, Older.
const rangeOf = (iso: string | null) => {
    if (!iso) return 'Older';
    const days = Math.floor((new Date().setHours(0, 0, 0, 0) - new Date(iso).setHours(0, 0, 0, 0)) / 86_400_000);

    return days <= 0 ? 'Today' : days === 1 ? 'Yesterday' : days < 7 ? 'This week' : 'Older';
};
const sort = useStorage<'newest' | 'oldest'>('factory.workSort', 'newest');
const toggleSort = () => (sort.value = sort.value === 'newest' ? 'oldest' : 'newest');
const shown = computed(() =>
    [...props.workItems]
        .sort((a, b) => (sort.value === 'newest' ? b.id - a.id : a.id - b.id))
        .filter((w) => w.id === props.selectedId || (filter.value === 'active' ? w.status !== 'dismissed' : filter.value === 'all' || w.status === filter.value))
        .map((item, index, all) => ({ item, heading: index === 0 || rangeOf(all[index - 1].created_at) !== rangeOf(item.created_at) ? rangeOf(item.created_at) : null })),
);

// What the filter shows, without the selected item that is kept on screen for other reasons. Running and dismissed items are not cleared.
const clearable = computed(() => props.workItems.filter((w) => (filter.value === 'active' ? w.status !== 'dismissed' : filter.value === 'all' || w.status === filter.value) && !['running', 'dismissed'].includes(w.status)));
const clear = async () => {
    const ok = await confirmAction({
        title: `Clear ${clearable.value.length} work item${clearable.value.length === 1 ? '' : 's'}?`,
        description: 'They leave the list without being run. The record keeps them as dismissed.',
        confirmLabel: 'Clear',
    });
    if (ok) router.post(`${props.base}/work-items/clear`, { ids: clearable.value.map((w) => w.id) }, { preserveScroll: true, onError: (e) => toast.error(e.clear ?? 'Could not clear these work items.') });
};

const href = (extra: Record<string, string | number | null>) => {
    const query = new URLSearchParams();
    if (props.conversationId) query.set('conversation', props.conversationId);
    for (const [key, value] of Object.entries(extra)) if (value) query.set(key, String(value));
    const q = query.toString();
    return q ? `${props.base}?${q}` : props.base;
};
</script>

<template>
    <section class="@container flex min-h-0 flex-col" aria-label="Resources">
        <div class="min-h-0 flex-1 overflow-y-auto">
            <PageTree :base="base" :pages="pages" :selected-page-id="selectedPageId" :conversation-id="conversationId" />

            <header class="flex flex-wrap items-center justify-between gap-x-2 gap-y-1 border-y px-4 py-2 text-sm">
                <span class="whitespace-nowrap font-semibold">Work items</span>
                <button v-if="clearable.length" type="button" class="text-xs text-muted-foreground hover:text-foreground" :title="`Dismiss the ${clearable.length} items in this view`" @click="clear">Clear {{ clearable.length }}</button>
                <select v-model="filter" aria-label="Filter work items" class="min-w-0 max-w-full rounded-md border bg-background px-1.5 py-0.5 text-xs text-muted-foreground">
                    <option value="active">Active ({{ workItems.length - count('dismissed') }})</option>
                    <option v-for="status in STATUSES" :key="status" :value="status">{{ status }} ({{ count(status) }})</option>
                    <option value="all">All ({{ workItems.length }})</option>
                </select>
            </header>
            <p v-if="!workItems.length" class="p-4 text-sm text-muted-foreground">None yet. Create one from a conversation.</p>
            <p v-else-if="!shown.length" class="p-4 text-sm text-muted-foreground">No work items match this filter.</p>
            <template v-for="({ item, heading }, index) in shown" :key="item.id">
                <div v-if="heading" class="flex items-center justify-between border-b bg-muted/40 px-4 py-1 text-[11px] font-medium uppercase tracking-wider text-muted-foreground">
                    <span>{{ heading }}</span>
                    <button
                        v-if="index === 0"
                        type="button"
                        class="flex items-center gap-1 normal-case tracking-normal hover:text-foreground"
                        :title="sort === 'newest' ? 'Newest first. Click for oldest first.' : 'Oldest first. Click for newest first.'"
                        :aria-label="`Sort: ${sort} first`"
                        @click="toggleSort"
                    >
                        {{ sort === 'newest' ? 'Newest' : 'Oldest' }}
                        <ArrowDown v-if="sort === 'newest'" class="size-3" />
                        <ArrowUp v-else class="size-3" />
                    </button>
                </div>
                <Link
                    :href="href({ item: item.id })"
                    preserve-scroll
                    class="flex flex-col gap-1.5 border-b px-4 py-3 text-sm hover:bg-muted @[20rem]:flex-row @[20rem]:items-start @[20rem]:justify-between @[20rem]:gap-2"
                    :class="{ 'bg-muted': item.id === selectedId }"
                >
                    <span class="line-clamp-2 min-w-0">{{ item.title }}</span>
                    <span class="flex shrink-0 items-center gap-2 @[20rem]:gap-2">
                        <Badge variant="secondary">{{ item.status }}</Badge>
                        <span class="text-xs text-muted-foreground @[20rem]:w-7 @[20rem]:text-right" :title="item.created_at ?? ''">{{ ago(item.created_at) }}</span>
                    </span>
                </Link>
            </template>
        </div>
    </section>
</template>
