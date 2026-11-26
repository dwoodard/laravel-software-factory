<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import MarkdownContent from '@/components/factory/MarkdownContent.vue';
import type { ChangeSetView } from '@/types/factory';

const props = defineProps<{
    base: string;
    itemId: number;
    set: ChangeSetView;
    canManage?: boolean;
}>();

const mode = ref<'none' | 'accept' | 'reject' | 'retry'>('none');
const text = ref('');
const minutes = ref('');
const category = ref('');
const CATEGORIES: [string, string][] = [
    ['wrong-goal', 'Wrong goal'],
    ['wrong-approach', 'Wrong approach'],
    ['broken', 'Broken'],
    ['incomplete', 'Incomplete'],
    ['too-large', 'Too large'],
    ['other', 'Other'],
];
const busy = ref(false);

const failed = (e: Record<string, string>) =>
    toast.error(String(Object.values(e)[0] ?? 'That did not work.'));

const send = (path: string, data: Record<string, string>, done: string) => {
    busy.value = true;
    router.post(
        `${props.base}/work-items/${props.itemId}/change-set/${path}`,
        data,
        {
            preserveScroll: true,
            onSuccess: () => {
                mode.value = 'none';
                text.value = '';
                toast.success(done);
            },
            onError: failed,
            onFinish: () => (busy.value = false),
        },
    );
};

const accept = () =>
    send(
        'decide',
        {
            decision: 'accept',
            ...(minutes.value ? { minutes: minutes.value } : {}),
        },
        'Accepted. Apply it with: factory pull ' + props.itemId,
    );
const reject = () =>
    send(
        'decide',
        { decision: 'reject', category: category.value, reason: text.value },
        'Rejected.',
    );
const retry = () =>
    send('retry', { note: text.value }, 'Sent back. A new run has started.');

const statusLabel = computed(
    () =>
        ({
            pending_review: 'Waiting for your review',
            accepted: `Accepted${props.set.decided_by ? ` by ${props.set.decided_by}` : ''}`,
            rejected: `Rejected${props.set.decided_by ? ` by ${props.set.decided_by}` : ''}`,
            superseded: 'Sent back for another run',
        })[props.set.status] ?? props.set.status,
);
const badge = (status: string) =>
    status === 'pass'
        ? 'default'
        : status === 'fail'
          ? 'destructive'
          : 'secondary';

// One class per diff line, so additions and removals read at a glance.
const lines = computed(() =>
    (props.set.patch ?? '').split('\n').map((line) => ({
        line,
        cls:
            line.startsWith('+++') || line.startsWith('---')
                ? 'text-muted-foreground'
                : line.startsWith('+')
                  ? 'bg-green-500/10 text-green-700 dark:text-green-400'
                  : line.startsWith('-')
                    ? 'bg-red-500/10 text-red-700 dark:text-red-400'
                    : line.startsWith('@@')
                      ? 'text-sky-700 dark:text-sky-400'
                      : '',
    })),
);
</script>

<template>
    <section class="mt-8 space-y-4 text-sm" data-testid="review">
        <div class="flex items-center justify-between gap-2">
            <h3 class="font-semibold">
                Review
                <span class="ml-1 font-normal text-muted-foreground">{{
                    statusLabel
                }}</span>
            </h3>
            <span class="text-xs text-muted-foreground"
                >Run {{ set.run_id }} · {{ set.run_status.replaceAll('_', ' ')
                }}<template v-if="set.seconds !== null">
                    · {{ set.seconds }}s</template
                >
                · ${{ set.cost.toFixed(2) }}</span
            >
        </div>

        <p v-if="set.too_large" class="text-destructive">
            This change is larger than the limit for one review. Look at it with
            care, or send it back to be split.
        </p>

        <div
            v-if="canManage && set.status === 'pending_review'"
            class="space-y-2"
        >
            <div v-if="mode === 'none'" class="flex gap-2">
                <Button size="sm" :disabled="busy" @click="mode = 'accept'"
                    >Accept</Button
                >
                <Button size="sm" variant="outline" @click="mode = 'reject'"
                    >Reject</Button
                >
                <Button size="sm" variant="ghost" @click="mode = 'retry'"
                    >Retry with note</Button
                >
            </div>
            <form
                v-else-if="mode === 'accept'"
                class="flex items-end gap-2"
                @submit.prevent="accept"
            >
                <label class="flex-1 text-xs text-muted-foreground"
                    >How long would this have taken you by hand? (minutes,
                    optional)
                    <input
                        v-model="minutes"
                        type="number"
                        min="1"
                        max="10000"
                        class="mt-1 block w-32 rounded-md border bg-transparent px-2 py-1 text-sm text-foreground"
                    />
                </label>
                <Button type="submit" size="sm" :disabled="busy">Accept</Button>
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    @click="mode = 'none'"
                    >Cancel</Button
                >
            </form>
            <form
                v-else
                class="space-y-2"
                @submit.prevent="mode === 'reject' ? reject() : retry()"
            >
                <select
                    v-if="mode === 'reject'"
                    v-model="category"
                    aria-label="What was wrong"
                    class="rounded-md border bg-transparent px-2 py-1"
                >
                    <option value="" disabled>What was wrong?</option>
                    <option
                        v-for="[value, label] in CATEGORIES"
                        :key="value"
                        :value="value"
                    >
                        {{ label }}
                    </option>
                </select>
                <textarea
                    v-model="text"
                    rows="2"
                    maxlength="2000"
                    :aria-label="
                        mode === 'reject'
                            ? 'Why it is rejected'
                            : 'What to do differently'
                    "
                    :placeholder="
                        mode === 'reject'
                            ? 'Why it is rejected (required)'
                            : 'What the next run should do differently'
                    "
                    class="w-full rounded-md border bg-transparent p-2"
                />
                <div class="flex gap-2">
                    <Button
                        type="submit"
                        size="sm"
                        :disabled="
                            busy ||
                            !text.trim() ||
                            (mode === 'reject' && !category)
                        "
                        >{{
                            mode === 'reject' ? 'Reject' : 'Start a new run'
                        }}</Button
                    >
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        @click="mode = 'none'"
                        >Cancel</Button
                    >
                </div>
            </form>
        </div>
        <p v-else-if="set.decision_reason" class="text-muted-foreground">
            {{ set.decision_reason }}
        </p>
        <p v-if="set.status === 'accepted' && set.commit" class="text-xs">
            Agents changed the factory's copy, not your folder. To bring this
            change into your checkout, run
            <code>factory pull {{ itemId }}</code> there. It goes onto a new
            branch <code>factory/wi-{{ itemId }}</code
            >.
        </p>

        <ol class="space-y-1">
            <li
                v-for="c in set.criteria"
                :key="c.position"
                class="flex items-start justify-between gap-2"
            >
                <span>{{ c.text }}</span>
                <Badge :variant="badge(c.status)">{{ c.status }}</Badge>
            </li>
        </ol>

        <!-- What the run went ahead with without the person. Accepting accepts what is still unanswered. -->
        <div v-if="set.assumptions?.length">
            <p class="mb-1 text-muted-foreground">Assumed without you</p>
            <ul class="space-y-1">
                <li
                    v-for="a in set.assumptions"
                    :key="a.id"
                    :data-testid="`assumption-${a.id}`"
                >
                    <span>{{ a.question }}</span>
                    <span class="text-muted-foreground">
                        Assumed: {{ a.assumed }}.</span
                    >
                    <span
                        v-if="a.differs"
                        class="text-destructive"
                    >
                        You answered "{{ a.answer }}": use Retry with note to
                        change it.</span
                    >
                    <span
                        v-else-if="a.status === 'pending'"
                        class="text-muted-foreground"
                    >
                        Not answered: accepting accepts it.</span
                    >
                </li>
            </ul>
        </div>

        <details v-if="set.plan">
            <summary class="cursor-pointer text-muted-foreground">Plan</summary>
            <MarkdownContent :source="set.plan" class="mt-2" />
        </details>
        <details v-if="set.review_findings" open>
            <summary class="cursor-pointer text-muted-foreground">
                Reviewer
            </summary>
            <MarkdownContent :source="set.review_findings" class="mt-2" />
        </details>

        <div>
            <p class="mb-1 text-muted-foreground">
                {{ set.files_changed }} files, +{{ set.insertions }} −{{
                    set.deletions
                }}
            </p>
            <ul class="mb-2 text-xs">
                <li v-for="f in set.files" :key="f.path">
                    <code>{{ f.path }}</code>
                    <span class="text-muted-foreground">
                        +{{ f.insertions }} −{{ f.deletions }}</span
                    >
                </li>
            </ul>
            <pre
                v-if="set.patch"
                class="max-h-[32rem] overflow-auto rounded-md border p-2 text-xs leading-5"
            ><span v-for="(l, i) in lines" :key="i" :class="['block', l.cls]">{{ l.line || ' ' }}</span></pre>
        </div>
    </section>
</template>
