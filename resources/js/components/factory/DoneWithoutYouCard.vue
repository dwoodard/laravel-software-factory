<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import { ago } from '@/lib/time';
import type { DoneWithoutYouView } from '@/types/factory';

// Deletes and dismissals agents made without the person. Each can be undone here; accepting them clears the list, and
// they stay undoable in Settings, Activity. Nothing an agent removed on its own goes unseen.
const props = defineProps<{
    base: string;
    entries: DoneWithoutYouView[];
    canManage?: boolean;
}>();

const options = {
    preserveScroll: true,
    preserveState: true,
    onError: (errors: Record<string, string>) =>
        toast.error(String(Object.values(errors)[0] ?? 'That did not work.')),
};
const undo = (entry: DoneWithoutYouView) =>
    router.post(`${props.base}/activity/${entry.id}/undo`, {}, {
        ...options,
        onSuccess: () => toast.success('Put back.'),
    });
const keep = () =>
    router.post(
        `${props.base}/activity/keep`,
        { through: Math.max(...props.entries.map((e) => e.id)) },
        options,
    );
</script>

<template>
    <section
        class="rounded-md border p-3 text-sm"
        data-testid="done-without-you"
    >
        <div class="flex items-center justify-between gap-2">
            <span class="text-xs text-muted-foreground"
                >Done without you: undo one, or accept
                {{ entries.length === 1 ? 'it' : 'them' }}</span
            >
            <Button
                v-if="canManage"
                size="sm"
                variant="ghost"
                title="The changes stay as they are and this list clears. You can still undo them in Settings, Activity."
                @click="keep"
                >Accept
                {{ entries.length === 1 ? 'change' : 'all changes' }}</Button
            >
        </div>
        <ul class="mt-1 space-y-1">
            <li
                v-for="e in entries"
                :key="e.id"
                class="flex items-start justify-between gap-2"
            >
                <span class="min-w-0"
                    >{{ e.actor }}: {{ e.summary }}
                    <span class="text-xs text-muted-foreground"
                        >{{ [e.what, ago(e.at)].filter(Boolean).join(' · ') }}</span
                    ></span
                >
                <Button
                    v-if="canManage"
                    size="sm"
                    variant="outline"
                    @click="undo(e)"
                    >Undo</Button
                >
            </li>
        </ul>
    </section>
</template>
