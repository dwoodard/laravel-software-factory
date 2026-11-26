<script setup lang="ts">
import {
    Check,
    ChevronDown,
    CircleCheck,
    CircleX,
    CornerUpLeft,
    Eye,
    FileText,
    History,
    LoaderCircle,
    Pencil,
    Terminal,
    X,
} from "@lucide/vue";
import { router } from "@inertiajs/vue3";
import { computed, nextTick, ref } from "vue";
import { toast } from "vue-sonner";
import { Button } from "@/components/ui/button";
import { ago } from "@/lib/time";
import type {
    CriterionView,
    SpecFeedbackView,
    SpecView,
} from "@/types/factory";

const props = defineProps<{
    base: string;
    itemId: number;
    spec: SpecView;
    canManage?: boolean;
}>();

const url = computed(() => `${props.base}/work-items/${props.itemId}/spec`);
const busy = ref(false);
const isDraft = computed(() => props.spec.status === "draft");
const fromLead = computed(() => props.spec.drafted_by === "agent");
const sentBack = computed(() => isDraft.value && !!props.spec.sent_back_at);
// What the person can do to a draft right now. A draft sent back waits for the lead's new one.
const canDecide = computed(
    () => props.canManage && isDraft.value && !sentBack.value,
);

const failed = (e: Record<string, string>) =>
    toast.error(
        String(e.spec ?? e.note ?? Object.values(e)[0] ?? "That did not work."),
    );

// --- how each criterion is proven, in the order a person reads them ---------------------------------------
const groups = computed(() =>
    (
        [
            {
                kind: "check",
                title: "Commands that must pass",
                hint: "Run in the change’s own copy of the project",
                icon: Terminal,
            },
            {
                kind: "evidence",
                title: "Files the change must touch",
                hint: "Shown by the agents’ tool calls",
                icon: FileText,
            },
            {
                kind: "review",
                title: "Judged by the reviewer",
                hint: "Read and decided, with a reason",
                icon: Eye,
            },
        ] as const
    )
        .map((g) => ({
            ...g,
            items: props.spec.criteria.filter((c) => c.kind === g.kind),
        }))
        .filter((g) => g.items.length),
);

const ran = computed(() =>
    props.spec.criteria.some((c) => c.status && c.status !== "unknown"),
);
const opened = ref<number | null>(null);

// --- remove one criterion, saying why ---------------------------------------------------------------------
const removeReasons = [
    "The pipeline already does this",
    "Another criterion covers it",
    "Says how, not what",
    "Not needed for this change",
];
const removing = ref<number | null>(null);
const removeWhy = ref("");
const removeInput = ref<HTMLInputElement | null>(null);

const startRemove = async (c: CriterionView) => {
    removing.value = c.position ?? null;
    removeWhy.value = "";
    await nextTick();
    removeInput.value?.focus();
};

const asPayload = (c: CriterionView) => ({
    text: c.text,
    kind: c.kind,
    check_name: c.kind === "check" ? c.check_name : null,
    check_arg: c.kind === "check" ? c.check_arg : null,
    files: c.kind === "evidence" ? c.files : null,
});

const confirmRemove = (c: CriterionView) => {
    busy.value = true;
    router.put(
        url.value,
        {
            goal: props.spec.goal,
            scope: props.spec.scope,
            criteria: props.spec.criteria
                .filter((x) => x.position !== c.position)
                .map(asPayload),
            reason: removeWhy.value.trim() || null,
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                removing.value = null;
                toast.success("Criterion removed.");
            },
            onError: failed,
            onFinish: () => (busy.value = false),
        },
    );
};

// --- send the whole draft back to the lead ----------------------------------------------------------------
const sendBackHints = [
    "Fewer criteria: keep only what proves the goal",
    "Drop criteria the pipeline already runs (tests, lint, stan)",
    "Don’t name tests, methods or files the change must create",
    "The goal is not what I asked for",
];
const sending = ref(false);
const note = ref("");
const noteInput = ref<HTMLTextAreaElement | null>(null);

const openSendBack = async () => {
    sending.value = true;
    await nextTick();
    noteInput.value?.focus();
};
const addHint = (hint: string) => {
    note.value = note.value.trim() ? `${note.value.trim()}\n${hint}` : hint;
    noteInput.value?.focus();
};
const sendBack = () => {
    busy.value = true;
    router.post(
        `${url.value}/send-back`,
        { note: note.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                sending.value = false;
                note.value = "";
                toast.success("Sent back. The lead is redrafting it.");
            },
            onError: failed,
            onFinish: () => (busy.value = false),
        },
    );
};

const post = (action: "approve" | "reopen", done: string) => {
    busy.value = true;
    router.post(
        `${url.value}/${action}`,
        {},
        {
            preserveScroll: true,
            onSuccess: () => toast.success(done),
            onError: failed,
            onFinish: () => (busy.value = false),
        },
    );
};

// --- edit the whole spec ----------------------------------------------------------------------------------
const editing = ref(false);
type Row = {
    text: string;
    kind: CriterionView["kind"];
    check_name: string;
    check_arg: string;
    files: string;
};
const form = ref<{
    goal: string;
    scopeIn: string;
    scopeOut: string;
    rows: Row[];
    reason: string;
}>({ goal: "", scopeIn: "", scopeOut: "", rows: [], reason: "" });

const list = (text: string) =>
    text
        .split(/[\n,]/)
        .map((s) => s.trim())
        .filter(Boolean);

const blankRow = (): Row => ({
    text: "",
    kind: props.spec.checks.length ? "check" : "review",
    check_name: props.spec.checks[0] ?? "",
    check_arg: "",
    files: "",
});

const startEditing = () => {
    form.value = {
        goal: props.spec.goal ?? "",
        scopeIn: (props.spec.scope?.in ?? []).join("\n"),
        scopeOut: (props.spec.scope?.out ?? []).join("\n"),
        rows: props.spec.criteria.length
            ? props.spec.criteria.map((c) => ({
                  text: c.text,
                  kind: c.kind,
                  check_name: c.check_name ?? props.spec.checks[0] ?? "",
                  check_arg: c.check_arg ?? "",
                  files: (c.files ?? []).join(", "),
              }))
            : [blankRow()],
        reason: "",
    };
    sending.value = false;
    removing.value = null;
    editing.value = true;
};

const kinds = [
    { value: "check", label: "Command", icon: Terminal },
    { value: "evidence", label: "Files", icon: FileText },
    { value: "review", label: "Reviewer", icon: Eye },
] as const;

// Saving makes the spec a draft again: a changed spec is approved again before it runs.
const save = () => {
    busy.value = true;
    router.put(
        url.value,
        {
            goal: form.value.goal,
            scope: {
                in: list(form.value.scopeIn),
                out: list(form.value.scopeOut),
            },
            criteria: form.value.rows.map((r) => ({
                text: r.text,
                kind: r.kind,
                check_name: r.kind === "check" ? r.check_name : null,
                check_arg:
                    r.kind === "check" && r.check_arg ? r.check_arg : null,
                files: r.kind === "evidence" ? list(r.files) : null,
            })),
            reason: form.value.reason.trim() || null,
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                editing.value = false;
                toast.success("Spec saved as a draft.");
            },
            onError: failed,
            onFinish: () => (busy.value = false),
        },
    );
};

// --- history ----------------------------------------------------------------------------------------------
const showHistory = ref(false);
const quote = (items: string[]) => items.map((t) => `“${t}”`).join(", ");
const describe = (f: SpecFeedbackView) =>
    f.kind === "send_back"
        ? "sent the draft back"
        : [
              f.removed.length && `removed ${quote(f.removed)}`,
              f.added.length && `added ${quote(f.added)}`,
              f.changed.length &&
                  `changed how ${f.changed.length === 1 ? "one criterion is" : `${f.changed.length} criteria are`} proven`,
              f.goal_changed && "rewrote the goal",
              f.scope_changed && "changed the scope",
          ]
              .filter(Boolean)
              .join("; ") || "edited the draft";
</script>

<template>
    <section class="mt-8 text-sm">
        <!-- Title, state and who wrote it -->
        <header class="mb-4 flex flex-wrap items-center gap-x-3 gap-y-1">
            <h3 class="font-semibold">Spec</h3>
            <span
                v-if="spec.status === 'ready'"
                class="inline-flex items-center gap-1 rounded-full bg-primary/10 px-2 py-0.5 text-xs font-medium text-primary"
            >
                <Check class="size-3" />Approved{{
                    spec.approved_by ? ` by ${spec.approved_by}` : ""
                }}
            </span>
            <span
                v-else-if="sentBack"
                class="inline-flex items-center gap-1 rounded-full bg-muted px-2 py-0.5 text-xs font-medium"
            >
                <LoaderCircle class="size-3 animate-spin" />Sent back · the lead
                is redrafting
            </span>
            <span
                v-else-if="isDraft"
                class="inline-flex items-center gap-1 rounded-full border border-primary/50 px-2 py-0.5 text-xs font-medium"
            >
                <span class="size-1.5 rounded-full bg-primary" />Waiting for
                your approval
            </span>
            <span
                v-if="spec.status !== 'none'"
                class="text-xs text-muted-foreground"
                >{{
                    fromLead ? "Drafted by the lead" : "Written by a person"
                }}</span
            >
            <span class="flex-1" />
            <Button
                v-if="canManage && !editing"
                size="sm"
                variant="ghost"
                @click="startEditing"
            >
                <Pencil class="size-3.5" />{{
                    spec.status === "none" ? "Write spec" : "Edit"
                }}
            </Button>
            <Button
                v-if="canManage && !editing && spec.status === 'ready'"
                size="sm"
                variant="outline"
                :disabled="busy"
                @click="post('reopen', 'Spec reopened.')"
                >Reopen</Button
            >
        </header>

        <!-- Editing the whole spec -->
        <form v-if="editing" class="space-y-5" @submit.prevent="save">
            <label class="block space-y-1">
                <span class="text-xs font-medium text-muted-foreground"
                    >Goal</span
                >
                <textarea
                    v-model="form.goal"
                    rows="2"
                    class="w-full rounded-md border bg-transparent p-2"
                />
            </label>
            <div class="grid gap-3 sm:grid-cols-2">
                <label class="block space-y-1">
                    <span class="text-xs font-medium text-muted-foreground"
                        >May change, one per line</span
                    >
                    <textarea
                        v-model="form.scopeIn"
                        rows="3"
                        class="w-full rounded-md border bg-transparent p-2 font-mono text-xs"
                    />
                </label>
                <label class="block space-y-1">
                    <span class="text-xs font-medium text-muted-foreground"
                        >Leaves alone, one per line</span
                    >
                    <textarea
                        v-model="form.scopeOut"
                        rows="3"
                        class="w-full rounded-md border bg-transparent p-2 font-mono text-xs"
                    />
                </label>
            </div>

            <fieldset class="space-y-2">
                <legend class="mb-1 text-xs font-medium text-muted-foreground">
                    Done when
                </legend>
                <div
                    v-for="(row, i) in form.rows"
                    :key="i"
                    class="space-y-2 rounded-lg border p-3"
                >
                    <div class="flex items-start gap-2">
                        <span
                            class="mt-1.5 w-4 shrink-0 text-right text-xs text-muted-foreground tabular-nums"
                            >{{ i + 1 }}</span
                        >
                        <textarea
                            v-model="row.text"
                            rows="1"
                            :aria-label="`Criterion ${i + 1}`"
                            placeholder="Something a reader can check is true"
                            class="min-h-8 min-w-0 flex-1 resize-y rounded-md border bg-transparent px-2 py-1"
                        />
                        <Button
                            type="button"
                            size="icon"
                            variant="ghost"
                            class="size-8 shrink-0"
                            :aria-label="`Remove criterion ${i + 1}`"
                            :disabled="form.rows.length <= 1"
                            @click="form.rows.splice(i, 1)"
                            ><X class="size-4"
                        /></Button>
                    </div>
                    <div class="ml-6 flex flex-wrap items-center gap-2">
                        <div
                            role="radiogroup"
                            :aria-label="`How criterion ${i + 1} is proven`"
                            class="inline-flex rounded-md border p-0.5"
                        >
                            <button
                                v-for="k in kinds"
                                :key="k.value"
                                type="button"
                                role="radio"
                                :aria-checked="row.kind === k.value"
                                :disabled="
                                    k.value === 'check' && !spec.checks.length
                                "
                                class="inline-flex items-center gap-1 rounded px-2 py-0.5 text-xs disabled:opacity-40"
                                :class="
                                    row.kind === k.value
                                        ? 'bg-accent font-medium text-accent-foreground'
                                        : 'text-muted-foreground hover:text-foreground'
                                "
                                @click="row.kind = k.value"
                            >
                                <component :is="k.icon" class="size-3" />{{
                                    k.label
                                }}
                            </button>
                        </div>
                        <template v-if="row.kind === 'check'">
                            <select
                                v-model="row.check_name"
                                aria-label="Command"
                                class="rounded-md border bg-transparent px-2 py-1 font-mono text-xs"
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
                                placeholder="argument, if the command takes one"
                                class="min-w-0 flex-1 rounded-md border bg-transparent px-2 py-1 font-mono text-xs"
                            />
                        </template>
                        <input
                            v-else-if="row.kind === 'evidence'"
                            v-model="row.files"
                            aria-label="Files"
                            placeholder="app/Some/File.php, tests/…"
                            class="min-w-0 flex-1 rounded-md border bg-transparent px-2 py-1 font-mono text-xs"
                        />
                    </div>
                </div>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    :disabled="form.rows.length >= 10"
                    @click="form.rows.push(blankRow())"
                    >Add criterion</Button
                >
                <p
                    v-if="!spec.checks.length"
                    class="text-xs text-muted-foreground"
                >
                    This project has no commands yet, so criteria are proven by
                    files or by the reviewer. An owner adds commands in
                    Settings, Commands.
                </p>
            </fieldset>

            <label v-if="fromLead" class="block space-y-1">
                <span class="text-xs font-medium text-muted-foreground"
                    >Why change the lead’s draft? Optional. It goes into the
                    trial report, so the lead’s drafting can be fixed.</span
                >
                <input
                    v-model="form.reason"
                    maxlength="500"
                    placeholder="For example: the pipeline already runs the tests"
                    class="w-full rounded-md border bg-transparent px-2 py-1"
                />
            </label>

            <div class="flex justify-end gap-2 border-t pt-3">
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    @click="editing = false"
                    >Cancel</Button
                >
                <Button type="submit" size="sm" :disabled="busy"
                    >Save draft</Button
                >
            </div>
        </form>

        <!-- Reading the spec -->
        <div v-else-if="spec.status !== 'none'" class="space-y-5">
            <p class="text-base leading-relaxed">{{ spec.goal }}</p>

            <div
                v-if="
                    spec.scope &&
                    (spec.scope.in.length || spec.scope.out.length)
                "
                class="grid gap-3 sm:grid-cols-2"
            >
                <div v-if="spec.scope.in.length" class="space-y-1.5">
                    <p class="text-xs font-medium text-muted-foreground">
                        May change
                    </p>
                    <ul class="flex flex-wrap gap-1.5">
                        <li
                            v-for="p in spec.scope.in"
                            :key="p"
                            class="rounded border bg-muted/40 px-1.5 py-0.5 font-mono text-xs break-all"
                        >
                            {{ p }}
                        </li>
                    </ul>
                </div>
                <div v-if="spec.scope.out.length" class="space-y-1.5">
                    <p class="text-xs font-medium text-muted-foreground">
                        Leaves alone
                    </p>
                    <ul class="flex flex-wrap gap-1.5">
                        <li
                            v-for="p in spec.scope.out"
                            :key="p"
                            class="rounded border border-dashed px-1.5 py-0.5 text-xs text-muted-foreground"
                        >
                            {{ p }}
                        </li>
                    </ul>
                </div>
            </div>

            <div class="space-y-4">
                <p class="text-xs font-medium text-muted-foreground">
                    Done when
                </p>
                <section v-for="g in groups" :key="g.kind" class="space-y-1.5">
                    <h4 class="flex items-baseline gap-2">
                        <component
                            :is="g.icon"
                            class="size-3.5 translate-y-0.5 text-muted-foreground"
                        />
                        <span class="text-xs font-semibold">{{ g.title }}</span>
                        <span class="text-xs text-muted-foreground">{{
                            g.hint
                        }}</span>
                    </h4>
                    <ul class="divide-y rounded-lg border">
                        <li
                            v-for="c in g.items"
                            :key="c.id ?? c.position"
                            class="group px-3 py-2"
                        >
                            <div class="flex items-start gap-2">
                                <span
                                    class="mt-0.5 w-4 shrink-0 text-right text-xs text-muted-foreground tabular-nums"
                                    >{{ c.position }}</span
                                >
                                <div class="min-w-0 flex-1 space-y-1">
                                    <p>{{ c.text }}</p>
                                    <p
                                        v-if="c.kind === 'check'"
                                        class="font-mono text-xs text-muted-foreground"
                                    >
                                        {{ c.check_name
                                        }}<template v-if="c.check_arg">
                                            {{ c.check_arg }}</template
                                        >
                                    </p>
                                    <ul
                                        v-else-if="
                                            c.kind === 'evidence' &&
                                            c.files?.length
                                        "
                                        class="flex flex-wrap gap-1"
                                    >
                                        <li
                                            v-for="f in c.files"
                                            :key="f"
                                            class="font-mono text-xs text-muted-foreground"
                                        >
                                            {{ f }}
                                        </li>
                                    </ul>
                                </div>
                                <button
                                    v-if="
                                        ran &&
                                        c.status &&
                                        c.status !== 'unknown'
                                    "
                                    type="button"
                                    class="inline-flex shrink-0 items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium"
                                    :class="
                                        c.status === 'pass'
                                            ? 'bg-primary/10 text-primary'
                                            : 'bg-destructive/15 text-destructive'
                                    "
                                    :aria-expanded="opened === c.position"
                                    :disabled="!c.detail"
                                    @click="
                                        opened =
                                            opened === c.position
                                                ? null
                                                : (c.position ?? null)
                                    "
                                >
                                    <CircleCheck
                                        v-if="c.status === 'pass'"
                                        class="size-3"
                                    /><CircleX v-else class="size-3" />{{
                                        c.status === "pass"
                                            ? "Passed"
                                            : "Failed"
                                    }}
                                </button>
                                <span
                                    v-else-if="spec.status === 'ready'"
                                    class="shrink-0 text-xs text-muted-foreground"
                                    >Not run yet</span
                                >
                                <Button
                                    v-if="
                                        canDecide &&
                                        removing !== c.position &&
                                        spec.criteria.length > 1
                                    "
                                    size="icon"
                                    variant="ghost"
                                    class="size-7 shrink-0 opacity-0 transition-opacity group-hover:opacity-100 focus-visible:opacity-100"
                                    :aria-label="`Remove criterion ${c.position}`"
                                    @click="startRemove(c)"
                                    ><X class="size-4"
                                /></Button>
                            </div>

                            <pre
                                v-if="c.detail && opened === c.position"
                                class="mt-2 ml-6 max-h-48 overflow-auto rounded bg-muted/50 p-2 text-xs whitespace-pre-wrap"
                                >{{ c.detail }}</pre>

                            <!-- Removing this one: say why, in a word or a sentence -->
                            <form
                                v-if="removing === c.position"
                                class="mt-2 ml-6 space-y-2 rounded-md border border-dashed p-2"
                                @submit.prevent="confirmRemove(c)"
                            >
                                <p class="text-xs text-muted-foreground">
                                    Why remove it? Optional, but it tells the
                                    lead what to stop doing.
                                </p>
                                <div class="flex flex-wrap gap-1.5">
                                    <button
                                        v-for="r in removeReasons"
                                        :key="r"
                                        type="button"
                                        class="rounded-full border px-2 py-0.5 text-xs"
                                        :class="
                                            removeWhy === r
                                                ? 'border-primary bg-primary/10'
                                                : 'hover:bg-accent'
                                        "
                                        @click="removeWhy = r"
                                    >
                                        {{ r }}
                                    </button>
                                </div>
                                <div class="flex gap-2">
                                    <input
                                        :ref="
                                            (el) =>
                                                (removeInput =
                                                    el as HTMLInputElement | null)
                                        "
                                        v-model="removeWhy"
                                        maxlength="500"
                                        placeholder="Or in your own words"
                                        class="min-w-0 flex-1 rounded-md border bg-transparent px-2 py-1 text-xs"
                                        @keydown.esc="removing = null"
                                    />
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="ghost"
                                        @click="removing = null"
                                        >Cancel</Button
                                    >
                                    <Button
                                        type="submit"
                                        size="sm"
                                        variant="destructive"
                                        :disabled="busy"
                                        >Remove</Button
                                    >
                                </div>
                            </form>
                        </li>
                    </ul>
                </section>
            </div>

            <!-- The decision on a draft -->
            <div
                v-if="canDecide"
                class="space-y-3 rounded-lg border border-primary/40 bg-primary/5 p-3"
            >
                <template v-if="!sending">
                    <div class="flex flex-wrap items-center gap-2">
                        <p class="mr-auto text-xs text-muted-foreground">
                            Approve it as it stands, or send it back to the lead
                            with what to change.
                        </p>
                        <Button
                            v-if="fromLead"
                            size="sm"
                            variant="outline"
                            @click="openSendBack"
                        >
                            <CornerUpLeft class="size-3.5" />Send back
                        </Button>
                        <Button
                            size="sm"
                            :disabled="busy"
                            @click="post('approve', 'Spec approved.')"
                        >
                            <Check class="size-3.5" />Approve spec
                        </Button>
                    </div>
                </template>
                <form v-else class="space-y-2" @submit.prevent="sendBack">
                    <label for="send-back-note" class="text-xs font-medium"
                        >What should the lead change?</label
                    >
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="h in sendBackHints"
                            :key="h"
                            type="button"
                            class="rounded-full border bg-background px-2 py-0.5 text-xs hover:bg-accent"
                            @click="addHint(h)"
                        >
                            + {{ h }}
                        </button>
                    </div>
                    <textarea
                        id="send-back-note"
                        ref="noteInput"
                        v-model="note"
                        rows="3"
                        maxlength="2000"
                        placeholder="The lead gets this note with its draft and the original request, then drafts again."
                        class="w-full rounded-md border bg-background p-2"
                        @keydown.esc="sending = false"
                    />
                    <div class="flex justify-end gap-2">
                        <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            @click="sending = false"
                            >Cancel</Button
                        >
                        <Button
                            type="submit"
                            size="sm"
                            :disabled="busy || note.trim().length < 3"
                        >
                            <CornerUpLeft class="size-3.5" />Send back to the
                            lead
                        </Button>
                    </div>
                </form>
            </div>
            <p
                v-else-if="canManage && sentBack"
                class="rounded-lg border border-dashed p-3 text-xs text-muted-foreground"
            >
                Sent back {{ ago(spec.sent_back_at) }} ago. You get a
                notification when the lead’s new draft is ready. To change it
                yourself instead, use Edit.
            </p>

            <!-- What a person changed or sent back, newest first -->
            <div v-if="spec.feedback.length">
                <button
                    type="button"
                    class="inline-flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground"
                    :aria-expanded="showHistory"
                    @click="showHistory = !showHistory"
                >
                    <History class="size-3.5" />History ({{
                        spec.feedback.length
                    }})<ChevronDown
                        class="size-3.5 transition-transform"
                        :class="showHistory && 'rotate-180'"
                    />
                </button>
                <ol v-if="showHistory" class="mt-2 space-y-2 border-l pl-3">
                    <li v-for="f in spec.feedback" :key="f.id" class="text-xs">
                        <p>
                            <span class="font-medium">{{
                                f.by ?? "Someone"
                            }}</span>
                            {{ describe(f) }}
                            <span class="text-muted-foreground"
                                >· {{ ago(f.at) }}</span
                            >
                        </p>
                        <p
                            v-if="f.note"
                            class="mt-0.5 whitespace-pre-line text-muted-foreground"
                        >
                            {{ f.note }}
                        </p>
                    </li>
                </ol>
            </div>
        </div>

        <p v-else class="text-muted-foreground">
            No spec yet. Ask the lead to draft one, or write it here.
        </p>
    </section>
</template>
