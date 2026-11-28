<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { toast } from 'vue-sonner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import type { DecisionView } from '@/types/factory';

// A question an agent put to the person. One click on an option answers it, or the person writes their own answer.
// A person who is not sure yet asks the agent to explain first: the question stays open while the agent answers in the
// conversation. The answer goes to the agent as a message, and the card stays as a record in Settings, Approvals.
const props = defineProps<{
    base: string;
    decision: DecisionView;
    canManage?: boolean;
}>();
const emit = defineEmits<{ changed: [] }>();

const own = ref('');
const send = (
    path: 'answer' | 'dismiss' | 'explain',
    data: Record<string, string> = {},
) =>
    router.post(`${props.base}/decisions/${props.decision.id}/${path}`, data, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            own.value = '';
            path === 'explain' &&
                toast.success(
                    `Asked ${props.decision.asked_by ?? 'the agent'} to explain. The question stays open.`,
                );
            emit('changed');
        },
        onError: (e) =>
            toast.error(String(Object.values(e)[0] ?? 'That did not work.')),
    });
</script>

<template>
    <section
        class="rounded-md border border-amber-500/50 p-3 text-sm"
        :class="{ 'opacity-70': decision.status !== 'pending' }"
        :data-testid="`decision-${decision.id}`"
    >
        <div class="flex items-center justify-between gap-2">
            <span class="flex items-center gap-2 text-xs text-muted-foreground"
                ><span
                    class="rounded bg-amber-500/20 px-1.5 py-0.5 font-medium tracking-wide whitespace-nowrap text-amber-700 uppercase dark:text-amber-400"
                    >Decision for you</span
                >from {{ decision.asked_by ?? 'an agent' }}</span
            >
            <span
                class="flex shrink-0 items-center gap-2 text-xs text-muted-foreground"
            >
                <span
                    v-if="
                        decision.status === 'pending' &&
                        decision.options.join() === 'Yes,No'
                    "
                    class="whitespace-nowrap"
                    >Yes or no</span
                >
                <Badge variant="secondary">{{
                    decision.status === 'pending'
                        ? 'waits on you'
                        : decision.status
                }}</Badge>
            </span>
        </div>
        <p class="mt-1 font-medium">{{ decision.question }}</p>
        <p
            v-if="decision.assumed && decision.status === 'pending'"
            class="mt-1 text-xs text-muted-foreground"
        >
            Going ahead with "{{ decision.assumed }}" until you answer. Answer
            only to change it.
        </p>
        <p
            v-if="decision.status === 'answered'"
            class="mt-1 text-xs text-muted-foreground"
        >
            Answered: {{ decision.answer }}
        </p>
        <template v-if="decision.status === 'pending'">
            <div
                v-if="decision.options.length"
                class="mt-2 flex flex-wrap gap-2"
            >
                <Button
                    v-for="o in decision.options"
                    :key="o"
                    size="sm"
                    variant="outline"
                    class="h-auto max-w-full py-1.5 text-left whitespace-normal"
                    :disabled="!canManage"
                    @click="send('answer', { answer: o })"
                    >{{ o }}</Button
                >
            </div>
            <form
                class="mt-2 flex gap-2"
                @submit.prevent="send('answer', { answer: own })"
            >
                <input
                    v-model="own"
                    type="text"
                    maxlength="2000"
                    :placeholder="
                        decision.options.length
                            ? 'Other: write your own answer, or what is unclear'
                            : 'Write your answer, or what is unclear'
                    "
                    :aria-label="`Answer question ${decision.id}`"
                    class="min-w-0 flex-1 rounded-md border bg-background px-2 py-1 text-xs"
                />
                <Button
                    type="submit"
                    size="sm"
                    :disabled="!canManage || !own.trim()"
                    >Send</Button
                >
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    :disabled="!canManage"
                    title="Not sure yet? The agent explains what each choice would do, with an example. The question stays open."
                    data-testid="decision-explain"
                    @click="send('explain', { about: own })"
                    >Explain first</Button
                >
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    :disabled="!canManage"
                    @click="send('dismiss')"
                    >Dismiss</Button
                >
            </form>
        </template>
    </section>
</template>
