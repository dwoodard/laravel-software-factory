<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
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

const adding = ref<'page' | 'folder' | null>(null);
const title = ref('');

const href = (extra: Record<string, string | number | null>) => {
    const query = new URLSearchParams();
    if (props.conversationId) query.set('conversation', props.conversationId);
    for (const [key, value] of Object.entries(extra)) if (value) query.set(key, String(value));
    const q = query.toString();
    return q ? `${props.base}?${q}` : props.base;
};

const roots = computed(() => props.pages.filter((p) => !p.parent_id));
const children = (id: number) => props.pages.filter((p) => p.parent_id === id);

const create = () => {
    if (!adding.value || !title.value.trim()) return;
    router.post(`${props.base}/pages`, { title: title.value.trim(), kind: adding.value }, {
        onSuccess: () => {
            adding.value = null;
            title.value = '';
        },
    });
};
</script>

<template>
    <section class="flex min-h-0 flex-col" aria-label="Resources">
        <div class="min-h-0 flex-1 overflow-y-auto">
            <header class="flex items-center justify-between border-b px-4 py-2 text-sm font-semibold">
                Pages
                <span class="flex gap-2 text-xs font-normal">
                    <button class="underline" @click="adding = 'page'">page</button>
                    <button class="underline" @click="adding = 'folder'">folder</button>
                </span>
            </header>
            <form v-if="adding" class="flex gap-2 border-b p-2" @submit.prevent="create">
                <input v-model="title" class="min-w-0 flex-1 rounded-md border bg-background px-2 py-1 text-sm" :placeholder="`New ${adding} title`" autofocus />
                <button class="text-xs underline" type="button" @click="adding = null">cancel</button>
            </form>
            <p v-if="!pages.length && !adding" class="px-4 py-3 text-sm text-muted-foreground">No pages yet.</p>
            <template v-for="p in roots" :key="p.id">
                <Link
                    :href="p.kind === 'page' ? href({ page: p.id }) : href({})"
                    preserve-scroll
                    class="block border-b px-4 py-2 text-sm hover:bg-muted"
                    :class="{ 'bg-muted': p.id === selectedPageId, 'font-medium': p.kind === 'folder' }"
                >
                    {{ p.title }}
                </Link>
                <Link
                    v-for="c in children(p.id)"
                    :key="c.id"
                    :href="href({ page: c.id })"
                    preserve-scroll
                    class="block border-b py-2 pr-4 pl-8 text-sm hover:bg-muted"
                    :class="{ 'bg-muted': c.id === selectedPageId }"
                >
                    {{ c.title }}
                </Link>
            </template>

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
