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

const action = computed(() => props.approval.action ?? {});
const who = computed(
    () => (action.value.asked_by as string | undefined) ?? 'An agent',
);
const tool = computed(() => action.value.tool as string | undefined);
// Exactly what the action touches, as the server listed it, so the person decides on the things and not a count.
const items = computed(() =>
    Array.isArray(action.value.items) ? (action.value.items as string[]) : [],
);
const args = computed(
    () => (action.value.arguments ?? {}) as Record<string, unknown>,
);

// A shell command is shown exactly as it will run, broken onto a new line after each ; && or || that is outside quotes.
// Every character stays, separators included, so what the person approves is what runs.
const splitCommand = (command: string): string[] => {
    const lines: string[] = [];
    let current = '';
    let quote: string | null = null;
    for (let i = 0; i < command.length; i++) {
        const ch = command[i];
        current += ch;
        if (quote) {
            if (ch === '\\' && quote === '"' && i + 1 < command.length)
                current += command[++i];
            else if (ch === quote) quote = null;
            continue;
        }
        if (ch === "'" || ch === '"') quote = ch;
        else if (
            ch === ';' ||
            ((ch === '&' || ch === '|') && command[i + 1] === ch)
        ) {
            if (ch !== ';') current += command[++i];
            lines.push(current.trim());
            current = '';
        }
    }
    if (current.trim() !== '') lines.push(current.trim());

    return lines;
};
const commands = computed(() =>
    tool.value === 'bash' && typeof args.value.command === 'string'
        ? splitCommand(args.value.command)
        : [],
);

// A command starts in the agent's own copy, but nothing stops it reaching other paths. Absolute paths, home folders and
// parent folders are where it can touch the real project or anything else, so they are picked out.
const OUTSIDE = /(?<=^|[\s'"=:(])(?:\/|~|\.\.(?:\/|$))[^\s'";|&)]*/g;
const outsidePaths = computed(() =>
    commands.value.length
        ? [...new Set(String(args.value.command ?? '').match(OUTSIDE) ?? [])]
        : [],
);
const reachesOut = computed(() => outsidePaths.value.length > 0);
// A command line cut into plain text and outside paths, so the paths can be marked where they appear.
const parts = (line: string) => {
    const out: { text: string; outside: boolean }[] = [];
    let last = 0;
    for (const m of line.matchAll(OUTSIDE)) {
        if (m.index! > last)
            out.push({ text: line.slice(last, m.index), outside: false });
        out.push({ text: m[0], outside: true });
        last = m.index! + m[0].length;
    }
    if (last < line.length)
        out.push({ text: line.slice(last), outside: false });

    return out;
};

// The factory's reading of each step, from the server; the step's text alone when there is none.
const steps = computed(() =>
    props.approval.explained?.length
        ? props.approval.explained
        : commands.value.map((command) => ({
              command,
              says: '',
              effect: 'unknown' as const,
          })),
);
const EFFECT: Record<string, string> = {
    reads: 'reads only',
    changes: 'changes files',
    runs: "runs code, which can do anything the project's code can",
    network: 'uses the network',
    unknown: 'not recognised: read it yourself',
};
// Why the agent says it needs this. It is the agent's claim, shown as such.
const purpose = computed(() =>
    typeof args.value.purpose === 'string' && args.value.purpose.trim()
        ? args.value.purpose.trim()
        : null,
);

// What the agent wants, in a few words. The summary the server wrote is the fallback.
const headline = computed(() =>
    commands.value.length
        ? `${who.value} wants to run this command`
        : `${who.value} asks: ${props.approval.summary ?? 'take an action that needs your approval'}`,
);

// For anything but a command, the arguments as plain "name: value" lines.
const fields = computed(() =>
    commands.value.length
        ? []
        : Object.entries(args.value)
              .filter(([key]) => key !== 'purpose')
              .map(([key, value]) => [
                  key.replaceAll('_', ' '),
                  typeof value === 'string' ? value : JSON.stringify(value),
              ]),
);
</script>

<template>
    <section
        class="rounded-md border border-primary/50 p-3 text-sm"
        :data-testid="`approval-${approval.id}`"
    >
        <p class="font-medium">{{ headline }}</p>
        <p v-if="approval.work_item" class="text-xs text-muted-foreground">
            For: {{ approval.work_item }}
        </p>

        <ul
            v-if="items.length"
            class="mt-2 max-h-48 space-y-0.5 overflow-y-auto rounded bg-muted p-2 text-xs"
            data-testid="approval-items"
        >
            <li v-for="item in items" :key="item">{{ item }}</li>
        </ul>

        <p v-if="purpose" class="mt-1">
            <span class="text-muted-foreground">Why, in its words:</span>
            {{ purpose }}
        </p>

        <ol v-if="steps.length" class="mt-2 space-y-2">
            <li v-for="(s, i) in steps" :key="i" class="rounded bg-muted p-2">
                <code
                    class="block font-mono text-xs leading-5 break-words whitespace-pre-wrap"
                    ><span class="text-muted-foreground select-none">$ </span
                    ><template v-for="(p, j) in parts(s.command)" :key="j"
                        ><mark
                            v-if="p.outside"
                            class="rounded-sm bg-destructive/15 px-0.5 text-foreground underline decoration-destructive decoration-2 underline-offset-2"
                            >{{ p.text }}</mark
                        ><template v-else>{{ p.text }}</template></template
                    ></code
                >
                <p v-if="s.says" class="mt-1 text-xs">
                    {{ s.says }}
                    <span
                        class="whitespace-nowrap"
                        :class="
                            s.effect === 'reads'
                                ? 'text-muted-foreground'
                                : s.effect === 'unknown'
                                  ? 'text-muted-foreground italic'
                                  : 'font-medium text-destructive'
                        "
                        >· {{ EFFECT[s.effect] }}</span
                    >
                </p>
            </li>
        </ol>
        <div
            v-if="reachesOut"
            class="mt-2 border-l-4 border-destructive pl-2 text-xs text-foreground"
            data-testid="approval-reaches-out"
        >
            <p class="font-medium">It reaches outside the agent's copy:</p>
            <ul class="mt-0.5 font-mono">
                <li v-for="p in outsidePaths" :key="p" class="break-words">
                    {{ p }}
                </li>
            </ul>
            <p class="mt-0.5 text-muted-foreground">
                It can read or change files there. Allow it only if that is what
                you want.
            </p>
        </div>
        <p
            v-else-if="commands.length"
            class="mt-1 text-xs text-muted-foreground"
        >
            It starts in the agent's own copy of the project. A command can
            still reach other folders, so read it before you allow it.
        </p>

        <dl v-if="fields.length" class="mt-2 space-y-1 text-xs">
            <div v-for="[key, value] in fields" :key="key" class="flex gap-2">
                <dt class="shrink-0 text-muted-foreground">{{ key }}</dt>
                <dd class="break-all">{{ value }}</dd>
            </div>
        </dl>

        <div v-if="canManage" class="mt-3 flex gap-2">
            <Button size="sm" :disabled="busy" @click="decide('approve')"
                >Yes, allow it</Button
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
