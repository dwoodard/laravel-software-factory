<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import DecisionCard from '@/components/factory/DecisionCard.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { confirmAction } from '@/composables/useConfirm';
import { ago } from '@/lib/time';
import type {
    BlueprintDetail,
    ChangeFocus,
    TemplateChangeView,
} from '@/types/factory';

// The meta-factory's focus pane: a blueprint version, the way the keeper's list opens it, or one change in a factory an
// owner keeps. A person decides here what the agents only draft: activating a version, upgrading a factory.
const props = defineProps<{
    base: string;
    blueprint: BlueprintDetail | null;
    change: ChangeFocus | null;
    canManage?: boolean;
}>();

type Tab = 'spec' | 'running' | 'changelog';
const tab = ref<Tab>('spec');
watch(
    () => props.blueprint?.key,
    () => (tab.value = 'spec'),
);

const done = (message: string) => ({
    preserveScroll: true,
    onSuccess: () => toast.success(message),
    onError: (errors: Record<string, string>) =>
        toast.error(String(Object.values(errors)[0] ?? 'That did not work.')),
});
const activate = (b: BlueprintDetail) =>
    router.post(
        `${props.base}/blueprints/${b.key}/${b.version}/activate`,
        {},
        done(`${b.key} v${b.version} is active. New factories start from it.`),
    );
const upgrade = async (uuid: string, name: string, version: number) => {
    const ok = await confirmAction({
        title: `Upgrade ${name} to v${version}?`,
        description:
            "Its team gets this version's runtime, model, prompts, tools, duties and lists, and any member it adds. Its mission and the members it added itself are kept.",
        confirmLabel: 'Upgrade',
    });
    if (ok)
        router.post(
            `${props.base}/meta/factories/${uuid}/upgrade`,
            { version },
            done(`${name} upgraded.`),
        );
};
// Human near the loop: every change waits for the person's yes. These are the stages it goes through on the way.
const stages = [
    'detected',
    'drafted',
    'built',
    'asked',
    'approved',
    'promoted',
] as const;
const stageIndex = (t: TemplateChangeView) => stages.indexOf(t.stage);
// Which files an entry has open, and the longest change among them, so each file's bar is to scale.
const openFiles = ref<Record<number, boolean>>({});
const widest = (files: { insertions: number; deletions: number }[]) =>
    Math.max(1, ...files.map((f) => f.insertions + f.deletions));
const abandon = async (id: number) => {
    const ok = await confirmAction({
        title: `Abandon CH-${id}?`,
        description:
            'The job stops here. Its work item stays in the builder for you to keep or dismiss.',
        confirmLabel: 'Abandon',
        destructive: true,
    });
    if (ok)
        router.post(
            `${props.base}/meta/template-changes/${id}/abandon`,
            {},
            done(`CH-${id} abandoned.`),
        );
};
const version = (key: string, v: number) =>
    `${props.base}?blueprint=${key}&v=${v}`;
const json = (v: unknown) => JSON.stringify(v, null, 2);
</script>

<template>
    <section
        class="flex min-h-0 flex-col overflow-y-auto"
        aria-label="Focus"
        data-testid="meta-focus"
    >
        <div v-if="blueprint" class="space-y-5 p-6">
            <header class="space-y-2">
                <p
                    class="text-xs tracking-wide text-muted-foreground uppercase"
                >
                    Blueprint · {{ blueprint.key }}
                </p>
                <div class="flex flex-wrap items-center gap-2">
                    <h1 class="text-2xl font-semibold">{{ blueprint.name }}</h1>
                    <Badge
                        :variant="
                            blueprint.status === 'active'
                                ? 'secondary'
                                : 'outline'
                        "
                        >v{{ blueprint.version }} {{ blueprint.status }}</Badge
                    >
                    <Button
                        v-if="canManage && blueprint.status !== 'active'"
                        size="sm"
                        @click="activate(blueprint)"
                        >Activate v{{ blueprint.version }}</Button
                    >
                </div>
                <p v-if="blueprint.description" class="text-sm">
                    {{ blueprint.description }}
                </p>
                <p class="flex flex-wrap gap-x-3 text-xs text-muted-foreground">
                    <span>{{ blueprint.runtime }} · {{ blueprint.model }}</span>
                    <span>by {{ blueprint.created_by }}</span>
                    <span v-if="blueprint.cloned_from"
                        >from {{ blueprint.cloned_from }}</span
                    >
                    <span>
                        Versions:
                        <Link
                            v-for="v in blueprint.versions"
                            :key="v.version"
                            :href="version(blueprint.key, v.version)"
                            class="ml-1 underline-offset-2 hover:underline"
                            :class="{
                                'font-semibold text-foreground':
                                    v.version === blueprint.version,
                            }"
                            >v{{ v.version }} {{ v.status }}</Link
                        >
                    </span>
                </p>
            </header>

            <dl class="grid grid-cols-2 gap-2 sm:grid-cols-5">
                <div
                    v-for="[label, value, hint] in [
                        [
                            'Agents',
                            blueprint.counts.agents,
                            'a lead and members',
                        ],
                        [
                            'Tools',
                            blueprint.counts.tools,
                            'beyond the defaults',
                        ],
                        ['Prompts', blueprint.counts.prompts, 'written for it'],
                        [
                            'Factories',
                            blueprint.counts.factories,
                            'running on it',
                        ],
                        ['Changes', blueprint.counts.changes, 'in its log'],
                    ] as const"
                    :key="label"
                    class="rounded-md border p-3"
                >
                    <dt class="text-xs text-muted-foreground">{{ label }}</dt>
                    <dd class="text-2xl font-semibold tabular-nums">
                        {{ value }}
                    </dd>
                    <dd class="text-[11px] text-muted-foreground">
                        {{ hint }}
                    </dd>
                </div>
            </dl>

            <nav class="flex gap-1 border-b text-sm" aria-label="Blueprint">
                <button
                    v-for="[id, label] in [
                        ['spec', 'Spec'],
                        [
                            'running',
                            `Running factories ${blueprint.counts.factories}`,
                        ],
                        [
                            'changelog',
                            `Changelog ${blueprint.counts.changes + blueprint.template_changes.length}`,
                        ],
                    ] as const"
                    :key="id"
                    type="button"
                    class="-mb-px border-b-2 px-3 py-1.5"
                    :class="
                        tab === id
                            ? 'border-foreground font-medium'
                            : 'border-transparent text-muted-foreground'
                    "
                    @click="tab = id"
                >
                    {{ label }}
                </button>
            </nav>

            <div v-if="tab === 'spec'" class="space-y-4 text-sm">
                <section data-testid="blueprint-system">
                    <h2 class="font-medium">The system</h2>
                    <p class="text-xs text-muted-foreground">
                        You, the agents a new factory starts with, and every
                        harness on the platform. A dashed harness is off until
                        someone turns it on.
                    </p>
                    <div class="mt-3 rounded-md border p-4">
                        <div class="flex flex-col items-center">
                            <div
                                class="rounded-md border px-4 py-2 text-center"
                            >
                                <p class="font-medium">You</p>
                                <p class="text-xs text-muted-foreground">
                                    near the loop
                                </p>
                            </div>
                            <div class="h-4 w-px bg-border" />
                            <div class="flex flex-wrap justify-center gap-2">
                                <div
                                    v-for="a in blueprint.agents"
                                    :key="a.name"
                                    class="rounded-md border px-3 py-2 text-center"
                                    :class="
                                        a.role === 'lead'
                                            ? 'border-foreground/60'
                                            : ''
                                    "
                                >
                                    <p class="font-medium">{{ a.name }}</p>
                                    <p class="text-xs text-muted-foreground">
                                        {{
                                            a.list
                                                ? `its list is ${a.list}`
                                                : 'keeps every list'
                                        }}
                                    </p>
                                </div>
                            </div>
                        </div>
                        <p
                            class="mt-4 text-xs tracking-wide text-muted-foreground uppercase"
                        >
                            {{
                                blueprint.harnesses.filter((h) => h.on.length)
                                    .length
                            }}
                            harnesses on: what the team can use
                        </p>
                        <div class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-4">
                            <div
                                v-for="h in blueprint.harnesses"
                                :key="h.group"
                                class="rounded-md border px-3 py-2 text-center"
                                :class="
                                    h.on.length
                                        ? 'bg-muted/40'
                                        : 'border-dashed text-muted-foreground'
                                "
                                :title="
                                    h.on.length
                                        ? `${h.on.join(', ')} · ${h.agents.join(', ')}`
                                        : 'Off until someone turns it on'
                                "
                            >
                                <p class="font-medium">
                                    {{ h.group }}
                                    <code
                                        v-if="h.key"
                                        class="ml-1 text-[10px] font-normal text-muted-foreground"
                                        >{{ h.key }}</code
                                    >
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {{
                                        h.on.length
                                            ? `${h.on.length} of ${h.tools} tools · ${h.agents.join(', ')}`
                                            : `${h.tools} tools, off`
                                    }}
                                </p>
                            </div>
                        </div>
                    </div>
                </section>
                <section v-if="blueprint.mission">
                    <h2 class="font-medium">
                        Mission a new factory starts with
                    </h2>
                    <p class="mt-1">{{ blueprint.mission }}</p>
                </section>
                <section>
                    <h2 class="font-medium">The team it makes</h2>
                    <ul class="mt-2 space-y-2">
                        <li
                            v-for="a in blueprint.agents"
                            :key="a.name"
                            class="rounded-md border p-3"
                        >
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-medium">{{ a.name }}</span>
                                <Badge variant="outline">{{ a.role }}</Badge>
                                <Badge v-if="a.duty" variant="outline"
                                    >duty: {{ a.duty }}</Badge
                                >
                                <Badge v-if="a.list" variant="outline"
                                    >list: {{ a.list }}</Badge
                                >
                                <span
                                    v-if="!a.own_prompt"
                                    class="text-xs text-muted-foreground"
                                    >default prompt</span
                                >
                            </div>
                            <p v-if="a.lane" class="mt-1 text-muted-foreground">
                                {{ a.lane }}
                            </p>
                            <p
                                v-if="a.tools.length"
                                class="mt-1 text-xs text-muted-foreground"
                            >
                                Tools: {{ a.tools.join(', ') }}
                            </p>
                        </li>
                        <li
                            v-if="blueprint.owner"
                            class="rounded-md border border-dashed p-3"
                        >
                            <span class="font-medium"
                                >Owner, one per running factory</span
                            >
                            <Badge
                                v-if="blueprint.owner.list"
                                variant="outline"
                                class="ml-2"
                                >list: {{ blueprint.owner.list }}</Badge
                            >
                            <p class="mt-1 text-muted-foreground">
                                {{ blueprint.owner.lane }}
                            </p>
                            <p class="mt-1 text-xs text-muted-foreground">
                                Tools: {{ blueprint.owner.tools.join(', ') }}
                            </p>
                        </li>
                    </ul>
                </section>
                <details>
                    <summary class="cursor-pointer text-muted-foreground">
                        The whole blueprint, as data
                    </summary>
                    <pre
                        class="mt-2 max-h-96 overflow-auto rounded bg-muted p-3 text-xs whitespace-pre-wrap"
                        >{{ json(blueprint.body) }}</pre>
                </details>
            </div>

            <div v-else-if="tab === 'running'" class="space-y-2 text-sm">
                <p
                    v-if="!blueprint.running.length"
                    class="text-muted-foreground"
                >
                    No factory runs on this blueprint yet. Ask the keeper to
                    spin one up.
                </p>
                <div
                    v-for="f in blueprint.running"
                    :key="f.id"
                    class="flex flex-wrap items-center justify-between gap-2 rounded-md border p-3"
                >
                    <span>
                        <a
                            :href="`/factories/${f.uuid}`"
                            class="font-medium underline-offset-2 hover:underline"
                            >{{ f.name }}</a
                        >
                        <span class="text-muted-foreground">
                            · {{ f.project }} · v{{ f.blueprint?.version }} ·
                            {{ f.owner ? `owner ${f.owner}` : 'no owner' }}
                        </span>
                    </span>
                    <Button
                        v-if="canManage && f.newer_blueprint"
                        size="sm"
                        @click="upgrade(f.uuid, f.name, f.newer_blueprint)"
                        >Upgrade to v{{ f.newer_blueprint }}</Button
                    >
                </div>
            </div>

            <div v-else class="space-y-3 text-sm">
                <p class="text-muted-foreground">
                    What changed in {{ blueprint.name }}, newest first. The
                    keeper writes changes that take code; they land here after
                    your one yes and your pull.
                </p>

                <article
                    v-for="t in blueprint.template_changes"
                    :key="`ch-${t.id}`"
                    class="rounded-md border p-3"
                    :class="
                        [
                            'activated',
                            'rejected',
                            'abandoned',
                            'declined',
                        ].includes(t.status)
                            ? ''
                            : 'border-amber-500/60'
                    "
                    data-testid="template-change"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span
                            ><span
                                class="font-mono text-xs text-muted-foreground"
                                >CH-{{ t.id }}</span
                            >
                            <span class="ml-2 font-medium">{{
                                t.title
                            }}</span></span
                        >
                        <span class="flex items-center gap-2">
                            <span
                                v-if="t.waits_on_you"
                                class="text-xs text-amber-600"
                                data-testid="waits-on-you"
                                >● waits on you</span
                            >
                            <Badge variant="outline">{{
                                t.status.replace('_', ' ')
                            }}</Badge>
                        </span>
                    </div>
                    <p class="mt-1 line-clamp-3 text-muted-foreground">
                        {{ t.goal }}
                    </p>
                    <div class="mt-3" data-testid="change-stages">
                        <div class="flex justify-between text-[11px]">
                            <span
                                v-for="st in stages"
                                :key="st"
                                :class="
                                    stageIndex(t) >= stages.indexOf(st)
                                        ? 'text-foreground'
                                        : 'text-muted-foreground'
                                "
                                >{{ st }}</span
                            >
                        </div>
                        <div class="mt-1 h-1.5 rounded-full bg-muted">
                            <div
                                class="h-1.5 rounded-full bg-emerald-500 transition-[width]"
                                :style="{
                                    width: `${(stageIndex(t) / (stages.length - 1)) * 100}%`,
                                }"
                            />
                        </div>
                    </div>
                    <DecisionCard
                        v-if="t.decision"
                        class="mt-3"
                        :base="base"
                        :decision="t.decision"
                        :can-manage="canManage"
                    />
                    <div
                        v-if="t.code"
                        class="mt-3 rounded-md border"
                        data-testid="template-change-code"
                    >
                        <p
                            class="flex flex-wrap items-center gap-2 border-b px-3 py-1.5 text-xs text-muted-foreground"
                        >
                            <span
                                >FILES {{ t.code.files_changed }} ·
                                <span class="text-green-600"
                                    >+{{ t.code.insertions }}</span
                                >
                                <span class="text-red-600"
                                    >−{{ t.code.deletions }}</span
                                ></span
                            >
                            <span v-if="t.code.commit" class="font-mono"
                                >commit {{ t.code.commit }}</span
                            >
                            <span
                                v-for="k in t.code.checks"
                                :key="k.check"
                                :class="
                                    k.passed ? 'text-green-600' : 'text-red-600'
                                "
                                >{{ k.passed ? '✓' : '✗' }} {{ k.check }}</span
                            >
                        </p>
                        <details
                            v-for="f in t.code.files"
                            :key="f.path"
                            class="group border-b last:border-b-0"
                        >
                            <summary
                                class="flex cursor-pointer list-none items-center justify-between gap-2 px-3 py-1.5 font-mono text-xs [&::-webkit-details-marker]:hidden"
                            >
                                <span class="truncate">{{ f.path }}</span>
                                <span
                                    ><span class="text-green-600"
                                        >+{{ f.insertions }}</span
                                    >
                                    <span class="text-red-600"
                                        >−{{ f.deletions }}</span
                                    ></span
                                >
                            </summary>
                            <pre
                                class="max-h-80 overflow-auto bg-muted/40 px-3 py-2 text-[11px] leading-snug"
                            ><span
                                v-for="(line, n) in f.diff.split('\n')"
                                :key="n"
                                class="block"
                                :class="
                                    line.startsWith('+') &&
                                    !line.startsWith('+++')
                                        ? 'bg-green-500/10 text-green-700 dark:text-green-400'
                                        : line.startsWith('-') &&
                                            !line.startsWith('---')
                                          ? 'bg-red-500/10 text-red-700 dark:text-red-400'
                                          : ''
                                "
                                >{{ line }}</span
                            ></pre>
                        </details>
                        <p
                            v-if="t.code.pull"
                            class="px-3 py-1.5 font-mono text-xs"
                        >
                            {{ t.code.pull }}
                        </p>
                    </div>
                    <p class="mt-2 text-xs text-muted-foreground">
                        Tools: {{ t.tools.join(', ')
                        }}<template v-if="t.agents">
                            · on at the start for
                            {{ t.agents.join(', ') }}</template
                        >
                    </p>
                    <p v-if="t.next" class="mt-1 text-xs">Next: {{ t.next }}</p>
                    <div class="mt-2 flex flex-wrap items-center gap-3 text-xs">
                        <a
                            v-if="t.builder && t.work_item"
                            :href="`/factories/${t.builder.uuid}?item=${t.work_item.id}`"
                            class="underline-offset-2 hover:underline"
                            >Work item {{ t.work_item.id }} in
                            {{ t.builder.name }}</a
                        >
                        <button
                            v-if="
                                canManage &&
                                ![
                                    'activated',
                                    'rejected',
                                    'abandoned',
                                    'declined',
                                ].includes(t.status)
                            "
                            type="button"
                            class="text-muted-foreground underline hover:text-foreground"
                            @click="abandon(t.id)"
                        >
                            Abandon
                        </button>
                    </div>
                </article>

                <article
                    v-for="c in blueprint.changes"
                    :key="c.id"
                    class="overflow-hidden rounded-md border"
                >
                    <div class="bg-muted/40 px-4 py-3">
                        <p
                            class="text-[11px] tracking-wide text-muted-foreground uppercase"
                        >
                            {{ c.heading }}
                        </p>
                        <p class="text-lg font-semibold">
                            {{ c.harness?.title ?? c.reason ?? c.kind }}
                        </p>
                        <ul
                            v-if="c.harness"
                            class="mt-1 space-y-0.5 font-mono text-xs"
                        >
                            <li v-for="tool in c.harness.tools" :key="tool">
                                {{ tool }}
                            </li>
                        </ul>
                        <p
                            v-if="c.harness?.agents"
                            class="mt-1 text-xs text-muted-foreground"
                        >
                            on at the start for
                            {{ c.harness.agents.join(', ') }}
                        </p>
                    </div>
                    <div class="space-y-1 px-4 py-3">
                        <div class="flex items-center justify-between gap-2">
                            <span
                                ><span
                                    class="font-mono text-xs text-muted-foreground"
                                    >{{ c.kind }}</span
                                >
                                <span class="ml-2 font-medium"
                                    >v{{ c.version }} ·
                                    {{ c.reason ?? c.heading }}</span
                                ></span
                            >
                            <span class="text-xs text-muted-foreground"
                                >{{ c.decided_by }} · {{ ago(c.at) }}</span
                            >
                        </div>
                        <p v-if="c.explains" class="text-muted-foreground">
                            {{ c.explains }}
                        </p>
                        <p v-if="c.harness" class="text-muted-foreground">
                            {{ c.harness.goal }}
                        </p>
                        <template v-if="c.harness?.files.length">
                            <ul class="space-y-0.5" aria-hidden="true">
                                <li
                                    v-for="f in c.harness.files.slice(0, 8)"
                                    :key="`bar-${f.path}`"
                                    class="flex items-center justify-end gap-2 font-mono text-[11px] text-muted-foreground"
                                >
                                    <span
                                        class="h-1.5 rounded-full bg-emerald-500/70"
                                        :style="{
                                            width: `${Math.max(4, ((f.insertions + f.deletions) / widest(c.harness.files)) * 160)}px`,
                                        }"
                                    />
                                    <span class="w-40 truncate">{{
                                        f.path.split('/').pop()
                                    }}</span>
                                </li>
                            </ul>
                            <p
                                class="flex flex-wrap items-center gap-2 text-xs text-muted-foreground"
                            >
                                <span
                                    v-if="c.harness.commit"
                                    class="font-mono"
                                    >{{ c.harness.commit }}</span
                                >
                                <span
                                    >{{ c.harness.files_changed }} files changed
                                    <span class="text-green-600"
                                        >+{{ c.harness.insertions }}</span
                                    >
                                    <span class="text-red-600"
                                        >−{{ c.harness.deletions }}</span
                                    ></span
                                >
                                <button
                                    type="button"
                                    class="underline hover:text-foreground"
                                    data-testid="open-change"
                                    @click="openFiles[c.id] = !openFiles[c.id]"
                                >
                                    {{
                                        openFiles[c.id]
                                            ? 'Close the change'
                                            : 'Open the change and its diff'
                                    }}
                                </button>
                                <a
                                    v-if="c.harness.review"
                                    :href="c.harness.review"
                                    class="underline hover:text-foreground"
                                    >Review in the builder</a
                                >
                            </p>
                            <div
                                v-if="openFiles[c.id]"
                                class="rounded-md border"
                                data-testid="change-files"
                            >
                                <p
                                    class="border-b px-3 py-1.5 text-xs text-muted-foreground"
                                >
                                    FILES {{ c.harness.files.length }} ·
                                    <span class="text-green-600"
                                        >+{{ c.harness.insertions }}</span
                                    >
                                    <span class="text-red-600"
                                        >−{{ c.harness.deletions }}</span
                                    >
                                    <template v-if="c.harness.commit">
                                        · commit
                                        {{ c.harness.commit }}</template
                                    >
                                </p>
                                <details
                                    v-for="f in c.harness.files"
                                    :key="f.path"
                                    class="group border-b last:border-b-0"
                                >
                                    <summary
                                        class="flex cursor-pointer list-none items-center justify-between gap-2 px-3 py-1.5 font-mono text-xs [&::-webkit-details-marker]:hidden"
                                    >
                                        <span
                                            class="flex min-w-0 items-center gap-1.5"
                                            ><span
                                                class="text-muted-foreground transition-transform group-open:rotate-90"
                                                aria-hidden="true"
                                                >›</span
                                            ><span class="truncate">{{
                                                f.path
                                            }}</span></span
                                        >
                                        <span
                                            ><span class="text-green-600"
                                                >+{{ f.insertions }}</span
                                            >
                                            <span class="text-red-600"
                                                >−{{ f.deletions }}</span
                                            ></span
                                        >
                                    </summary>
                                    <pre
                                        class="max-h-80 overflow-auto bg-muted/40 px-3 py-2 text-[11px] leading-snug"
                                    ><span
                                        v-for="(line, n) in f.diff.split('\n')"
                                        :key="n"
                                        class="block"
                                        :class="
                                            line.startsWith('+') &&
                                            !line.startsWith('+++')
                                                ? 'bg-green-500/10 text-green-700 dark:text-green-400'
                                                : line.startsWith('-') &&
                                                    !line.startsWith('---')
                                                  ? 'bg-red-500/10 text-red-700 dark:text-red-400'
                                                  : line.startsWith('@@')
                                                    ? 'text-muted-foreground'
                                                    : ''
                                        "
                                        >{{ line }}</span
                                    ></pre>
                                </details>
                            </div>
                        </template>
                        <details
                            v-if="(c.before || c.after) && !c.explains"
                            class="text-xs"
                        >
                            <summary
                                class="cursor-pointer text-muted-foreground"
                            >
                                Before and after
                            </summary>
                            <div class="mt-2 grid grid-cols-2 gap-2">
                                <pre
                                    class="max-h-48 overflow-auto rounded bg-red-500/10 p-2 whitespace-pre-wrap"
                                    >{{ json(c.before) }}</pre>
                                <pre
                                    class="max-h-48 overflow-auto rounded bg-green-500/10 p-2 whitespace-pre-wrap"
                                    >{{ json(c.after) }}</pre>
                            </div>
                        </details>
                    </div>
                </article>
            </div>
        </div>

        <div v-else-if="change" class="space-y-4 p-6 text-sm">
            <header class="space-y-1">
                <p
                    class="text-xs tracking-wide text-muted-foreground uppercase"
                >
                    Change {{ change.id }} ·
                    <a
                        :href="`/factories/${change.factory.uuid}`"
                        class="underline-offset-2 hover:underline"
                        >{{ change.factory.name }}</a
                    >
                </p>
                <h1 class="text-xl font-semibold">
                    {{ change.kind }} ·
                    {{ change.subject_name ?? change.subject }}
                </h1>
                <p class="text-xs text-muted-foreground">
                    {{ change.decided_by }} · {{ ago(change.at) }}
                </p>
            </header>
            <p v-if="change.reason">{{ change.reason }}</p>
            <div class="grid grid-cols-2 gap-2 text-xs">
                <div>
                    <p class="mb-1 text-muted-foreground">Before</p>
                    <pre
                        class="max-h-[60vh] overflow-auto rounded bg-red-500/10 p-2 whitespace-pre-wrap"
                        >{{ json(change.before) }}</pre>
                </div>
                <div>
                    <p class="mb-1 text-muted-foreground">After</p>
                    <pre
                        class="max-h-[60vh] overflow-auto rounded bg-green-500/10 p-2 whitespace-pre-wrap"
                        >{{ json(change.after) }}</pre>
                </div>
            </div>
        </div>
    </section>
</template>
