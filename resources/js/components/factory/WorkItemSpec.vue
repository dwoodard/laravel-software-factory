<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import type { CriterionView, SpecView } from '@/types/factory';

const props = defineProps<{
    base: string;
    itemId: number;
    spec: SpecView;
    canManage?: boolean;
}>();

const editing = ref(false);
const saving = ref(false);
type Row = {
    text: string;
    kind: CriterionView['kind'];
    check_name: string;
    check_arg: string;
    files: string;
};
const form = ref<{
    goal: string;
    scopeIn: string;
    scopeOut: string;
    rows: Row[];
}>({
    goal: '',
    scopeIn: '',
    scopeOut: '',
    rows: [],
});

const list = (text: string) =>
    text
        .split(/[\n,]/)
        .map((s) => s.trim())
        .filter(Boolean);

const startEditing = () => {
    form.value = {
        goal: props.spec.goal ?? '',
        scopeIn: (props.spec.scope?.in ?? []).join('\n'),
        scopeOut: (props.spec.scope?.out ?? []).join('\n'),
        rows: props.spec.criteria.length
            ? props.spec.criteria.map((c) => ({
                  text: c.text,
                  kind: c.kind,
                  check_name: c.check_name ?? '',
                  check_arg: c.check_arg ?? '',
                  files: (c.files ?? []).join(', '),
              }))
            : [
                  {
                      text: '',
                      kind: props.spec.checks.length ? 'check' : 'review',
                      check_name: props.spec.checks[0] ?? '',
                      check_arg: '',
                      files: '',
                  },
              ],
    };
    editing.value = true;
};

const addRow = () =>
    form.value.rows.push({
        text: '',
        kind: 'review',
        check_name: props.spec.checks[0] ?? '',
        check_arg: '',
        files: '',
    });
const removeRow = (i: number) => form.value.rows.splice(i, 1);

const failed = (e: Record<string, string>) =>
    toast.error(
        String(e.spec ?? Object.values(e)[0] ?? 'Could not save the spec.'),
    );

// Saving makes the spec a draft again: a changed spec is approved again before it runs.
const save = () => {
    saving.value = true;
    router.put(
        `${props.base}/work-items/${props.itemId}/spec`,
        {
            goal: form.value.goal,
            scope: {
                in: list(form.value.scopeIn),
                out: list(form.value.scopeOut),
            },
            criteria: form.value.rows.map((r) => ({
                text: r.text,
                kind: r.kind,
                check_name: r.kind === 'check' ? r.check_name : null,
                check_arg:
                    r.kind === 'check' && r.check_arg ? r.check_arg : null,
                files: r.kind === 'evidence' ? list(r.files) : null,
            })),
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                editing.value = false;
                toast.success('Spec saved as a draft.');
            },
            onError: failed,
            onFinish: () => (saving.value = false),
        },
    );
};

const post = (action: 'approve' | 'reopen', done: string) =>
    router.post(
        `${props.base}/work-items/${props.itemId}/spec/${action}`,
        {},
        {
            preserveScroll: true,
            onSuccess: () => toast.success(done),
            onError: failed,
        },
    );

const statusLabel = computed(
    () =>
        ({
            none: 'No spec',
            draft: 'Draft: waiting for approval',
            ready: `Approved${props.spec.approved_by ? ` by ${props.spec.approved_by}` : ''}`,
        })[props.spec.status],
);
const badge = (status?: string) =>
    status === 'pass'
        ? 'default'
        : status === 'fail'
          ? 'destructive'
          : 'secondary';
const how = (c: CriterionView) =>
    c.kind === 'check'
        ? `check ${c.check_name}${c.check_arg ? ` ${c.check_arg}` : ''}`
        : c.kind === 'evidence'
          ? `evidence: ${(c.files ?? []).join(', ')}`
          : 'review';
</script>

<template>
    <section class="mt-8">
        <div class="mb-2 flex items-center justify-between gap-2">
            <h3 class="text-sm font-semibold">
                Spec
                <span class="ml-1 font-normal text-muted-foreground">{{
                    statusLabel
                }}</span>
            </h3>
            <div v-if="canManage && !editing" class="flex gap-2">
                <Button size="sm" variant="ghost" @click="startEditing">{{
                    spec.status === 'none' ? 'Write spec' : 'Edit'
                }}</Button>
                <Button
                    v-if="spec.status === 'ready'"
                    size="sm"
                    variant="outline"
                    @click="post('reopen', 'Spec reopened.')"
                    >Reopen</Button
                >
                <Button
                    v-if="spec.status === 'draft'"
                    size="sm"
                    @click="post('approve', 'Spec approved.')"
                    >Approve spec</Button
                >
            </div>
        </div>

        <form v-if="editing" class="space-y-3 text-sm" @submit.prevent="save">
            <label class="block">
                <span class="text-xs text-muted-foreground">Goal</span>
                <textarea
                    v-model="form.goal"
                    rows="2"
                    class="mt-1 w-full rounded-md border bg-transparent p-2"
                />
            </label>
            <div class="grid grid-cols-2 gap-3">
                <label class="block">
                    <span class="text-xs text-muted-foreground"
                        >In scope, one per line</span
                    >
                    <textarea
                        v-model="form.scopeIn"
                        rows="3"
                        class="mt-1 w-full rounded-md border bg-transparent p-2"
                    />
                </label>
                <label class="block">
                    <span class="text-xs text-muted-foreground"
                        >Out of scope, one per line</span
                    >
                    <textarea
                        v-model="form.scopeOut"
                        rows="3"
                        class="mt-1 w-full rounded-md border bg-transparent p-2"
                    />
                </label>
            </div>
            <div
                v-for="(row, i) in form.rows"
                :key="i"
                class="space-y-2 rounded-md border p-3"
            >
                <div class="flex gap-2">
                    <input
                        v-model="row.text"
                        :aria-label="`Criterion ${i + 1}`"
                        placeholder="The criterion, testable by reading it"
                        class="min-w-0 flex-1 rounded-md border bg-transparent px-2 py-1"
                    />
                    <select
                        v-model="row.kind"
                        aria-label="Kind"
                        class="rounded-md border bg-transparent px-2 py-1"
                    >
                        <option value="check">check</option>
                        <option value="evidence">evidence</option>
                        <option value="review">review</option>
                    </select>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        @click="removeRow(i)"
                        >Remove</Button
                    >
                </div>
                <div v-if="row.kind === 'check'" class="flex gap-2">
                    <select
                        v-model="row.check_name"
                        aria-label="Check"
                        class="rounded-md border bg-transparent px-2 py-1"
                    >
                        <option
                            v-for="name in spec.checks"
                            :key="name"
                            :value="name"
                        >
                            {{ name }}
                        </option>
                    </select>
                    <input
                        v-model="row.check_arg"
                        aria-label="Argument"
                        placeholder="Argument, for a check with {arg}"
                        class="min-w-0 flex-1 rounded-md border bg-transparent px-2 py-1"
                    />
                </div>
                <input
                    v-if="row.kind === 'evidence'"
                    v-model="row.files"
                    aria-label="Files"
                    placeholder="Files inside the project, comma separated"
                    class="w-full rounded-md border bg-transparent px-2 py-1"
                />
            </div>
            <p v-if="!spec.checks.length" class="text-xs text-muted-foreground">
                This project has no checks, so criteria are evidence or review.
                An owner sets checks in Settings, Commands.
            </p>
            <div class="flex gap-2">
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    :disabled="form.rows.length >= 10"
                    @click="addRow"
                    >Add criterion</Button
                >
                <span class="flex-1" />
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    @click="editing = false"
                    >Cancel</Button
                >
                <Button type="submit" size="sm" :disabled="saving"
                    >Save draft</Button
                >
            </div>
        </form>

        <div v-else-if="spec.status !== 'none'" class="space-y-3 text-sm">
            <p>{{ spec.goal }}</p>
            <dl
                v-if="spec.scope"
                class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-xs"
            >
                <template v-if="spec.scope.in.length">
                    <dt class="text-muted-foreground">In scope</dt>
                    <dd>{{ spec.scope.in.join(', ') }}</dd>
                </template>
                <template v-if="spec.scope.out.length">
                    <dt class="text-muted-foreground">Out</dt>
                    <dd>{{ spec.scope.out.join(', ') }}</dd>
                </template>
            </dl>
            <ol class="space-y-2">
                <li
                    v-for="c in spec.criteria"
                    :key="c.id"
                    class="rounded-md border p-2"
                >
                    <div class="flex items-start justify-between gap-2">
                        <span>{{ c.position }}. {{ c.text }}</span>
                        <Badge :variant="badge(c.status)">{{ c.status }}</Badge>
                    </div>
                    <p class="mt-1 text-xs text-muted-foreground">
                        {{ how(c) }}
                    </p>
                    <pre
                        v-if="c.detail"
                        class="mt-1 max-h-40 overflow-auto text-xs whitespace-pre-wrap text-muted-foreground"
                        >{{ c.detail }}</pre>
                </li>
            </ol>
        </div>
        <p v-else class="text-sm text-muted-foreground">
            No spec yet. Ask the lead to draft one, or write it here.
        </p>
    </section>
</template>
