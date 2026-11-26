<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import type { ApprovalView } from '@/types/factory';

// An action an agent wants to take that needs the owner's yes first, such as a command or a runtime switch. It sits above
// the message box, where the person is looking, and one click decides it. The agent that asked is told either way.
const props = defineProps<{
    base: string;
    approval: ApprovalView;
    canManage?: boolean;
}>();

const busy = ref(false);
const decide = (decision: 'approve' | 'deny') => {
    busy.value = true;
    router.post(
        `${props.base}/approvals/${props.approval.id}/decide`,
        { decision },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () =>
                toast.success(
                    decision === 'approve'
                        ? 'Approved. The agent carries on.'
                        : 'Denied. The agent has been told.',
                ),
            onError: (e) =>
                toast.error(
                    String(Object.values(e)[0] ?? 'That did not work.'),
                ),
            onFinish: () => (busy.value = false),
        },
    );
};

const askedBy = computed(
    () => (props.approval.action?.asked_by as string | undefined) ?? 'An agent',
);
const tool = computed(() => props.approval.action?.tool as string | undefined);
const details = computed(() => {
    const args = props.approval.action?.arguments;
    return args ? JSON.stringify(args, null, 2) : null;
});
</script>

<template>
    <section
        class="rounded-md border border-sky-500/50 p-3 text-sm"
        :data-testid="`approval-${approval.id}`"
    >
        <div class="flex items-center justify-between gap-2">
            <span class="text-xs text-muted-foreground"
                >{{ askedBy }} asks for your approval
                <template v-if="approval.work_item">
                    · {{ approval.work_item }}</template
                ></span
            >
            <code v-if="tool" class="text-xs text-muted-foreground">{{
                tool
            }}</code>
        </div>
        <p class="mt-1 font-medium">
            {{ approval.summary ?? 'Take an action that needs your approval' }}
        </p>
        <details v-if="details" class="mt-1">
            <summary class="cursor-pointer text-xs text-muted-foreground">
                Exactly what it will do
            </summary>
            <pre
                class="mt-1 max-h-40 overflow-auto rounded bg-muted p-2 text-xs whitespace-pre-wrap"
                >{{ details }}</pre>
        </details>
        <div v-if="canManage" class="mt-2 flex gap-2">
            <Button size="sm" :disabled="busy" @click="decide('approve')"
                >Yes</Button
            >
            <Button
                size="sm"
                variant="outline"
                :disabled="busy"
                @click="decide('deny')"
                >No</Button
            >
        </div>
        <p v-else class="mt-2 text-xs text-muted-foreground">
            Waiting for the project's owner to decide.
        </p>
    </section>
</template>
