<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import type { AgentSummary, FactorySummary, SelectedItem, WorkItemSummary } from '@/types/factory';

const props = defineProps<{
    base: string;
    factory: FactorySummary;
    agent: AgentSummary | null;
    workItems: WorkItemSummary[];
    item: SelectedItem | null;
}>();

const run = () => {
    if (props.item) router.post(`${props.base}/work-items/${props.item.id}/run`, {}, { preserveScroll: true });
};

const time = (value: string | null) => (value ? new Date(value).toLocaleString() : '');
</script>

<template>
    <section class="flex min-h-0 flex-col" aria-label="Focus">
        <div v-if="item" class="min-h-0 flex-1 overflow-y-auto p-6">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h2 class="text-lg font-semibold">{{ item.title }}</h2>
                    <Badge variant="secondary" class="mt-1">{{ item.status }}</Badge>
                    <Link
                        v-if="item.conversation_id"
                        :href="`${base}?conversation=${item.conversation_id}&item=${item.id}`"
                        class="ml-2 text-xs text-muted-foreground underline"
                    >
                        from conversation
                    </Link>
                </div>
                <Button :disabled="!agent" @click="run">Run</Button>
            </div>
            <p v-if="item.description" class="mt-4 text-sm whitespace-pre-wrap">{{ item.description }}</p>

            <h3 class="mt-8 mb-2 text-sm font-semibold">Runs</h3>
            <p v-if="!item.runs.length" class="text-sm text-muted-foreground">Not run yet.</p>
            <article v-for="r in item.runs" :key="r.id" class="mb-4 rounded-lg border p-4">
                <header class="flex items-center justify-between text-sm">
                    <span class="font-medium">Run {{ r.id }}<span v-if="r.agent" class="text-muted-foreground"> · {{ r.agent }}</span></span>
                    <Badge variant="secondary">{{ r.status }}</Badge>
                </header>
                <p class="mt-1 text-xs text-muted-foreground">
                    {{ time(r.started_at) }}<span v-if="r.finished_at"> to {{ time(r.finished_at) }}</span>
                </p>
                <div v-for="s in r.steps" :key="s.key" class="mt-3 border-t pt-3 text-sm">
                    <div class="text-xs text-muted-foreground">{{ s.type }} step · {{ s.status }} · attempts {{ s.attempts }}</div>
                    <pre v-if="s.output" class="mt-2 font-sans whitespace-pre-wrap">{{ s.output }}</pre>
                    <p v-if="s.error" class="mt-2 text-destructive">{{ s.error }}</p>
                </div>
            </article>
        </div>

        <div v-else class="flex-1 overflow-y-auto p-6">
            <h2 class="text-lg font-semibold">{{ factory.name }}</h2>
            <p class="text-sm text-muted-foreground">{{ factory.project }} · {{ factory.lifecycle }} · {{ factory.status }}</p>
            <p v-if="factory.mission" class="mt-4 text-sm">{{ factory.mission }}</p>
            <dl v-if="agent" class="mt-6 grid max-w-md grid-cols-[8rem_1fr] gap-y-1 text-sm">
                <dt class="text-muted-foreground">Agent</dt><dd>{{ agent.name }}</dd>
                <dt class="text-muted-foreground">Runtime</dt><dd>{{ agent.runtime }}</dd>
                <dt class="text-muted-foreground">Model</dt><dd>{{ agent.provider }} {{ agent.model }}</dd>
                <dt class="text-muted-foreground">Work items</dt><dd>{{ workItems.length }}</dd>
            </dl>
            <p v-else class="mt-6 text-sm text-destructive">This factory has no agent yet.</p>
            <p class="mt-8 text-sm text-muted-foreground">Select a work item on the left, or talk to the agent on the right.</p>
        </div>
    </section>
</template>
