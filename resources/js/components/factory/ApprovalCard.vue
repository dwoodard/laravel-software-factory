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

// A command starts in the agent's own copy, but nothing stops it reaching other paths. One that names an absolute path,
// a home folder or a parent folder is called out, because that is where it can touch the real project or anything else.
const reachesOut = computed(
    () =>
        commands.value.length > 0 &&
        /(^|[\s'"=:(])(\/|~|\.\.\/|\.\.$)/.test(
            String(args.value.command ?? ''),
        ),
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
        : Object.entries(args.value).map(([key, value]) => [
              key.replaceAll('_', ' '),
              typeof value === 'string' ? value : JSON.stringify(value),
          ]),
);
</script>

<template>
    <section
        class="rounded-md border border-sky-500/50 p-3 text-sm"
        :data-testid="`approval-${approval.id}`"
    >
        <p class="font-medium">{{ headline }}</p>
        <p v-if="approval.work_item" class="text-xs text-muted-foreground">
            For: {{ approval.work_item }}
        </p>

        <ol
            v-if="commands.length"
            class="mt-2 space-y-1 rounded bg-muted p-2 font-mono text-xs"
        >
            <li
                v-for="(c, i) in commands"
                :key="i"
                class="break-all whitespace-pre-wrap"
            >
                <span class="text-muted-foreground select-none">$ </span>{{ c }}
            </li>
        </ol>
        <p
            v-if="reachesOut"
            class="mt-2 rounded border border-amber-500/60 bg-amber-500/10 p-2 text-xs text-amber-800 dark:text-amber-300"
            data-testid="approval-reaches-out"
        >
            This command names a path outside the agent's copy. It can read or
            change files there, such as your real project. Check those paths
            before you allow it.
        </p>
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
