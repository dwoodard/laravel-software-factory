<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { confirmAction } from '@/composables/useConfirm';
import { ago } from '@/lib/time';
import type { BlueprintDetail, ChangeFocus } from '@/types/factory';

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
                        ['changelog', `Changelog ${blueprint.counts.changes}`],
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
                                <p class="font-medium">{{ h.group }}</p>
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

            <div v-else class="space-y-2 text-sm">
                <article
                    v-for="c in blueprint.changes"
                    :key="c.id"
                    class="rounded-md border p-3"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-medium"
                            >v{{ c.version }} · {{ c.kind }}</span
                        >
                        <span class="text-xs text-muted-foreground"
                            >{{ c.decided_by }} · {{ ago(c.at) }}</span
                        >
                    </div>
                    <p v-if="c.reason" class="mt-1">{{ c.reason }}</p>
                    <div
                        v-if="c.before || c.after"
                        class="mt-2 grid grid-cols-2 gap-2 text-xs"
                    >
                        <pre
                            class="max-h-48 overflow-auto rounded bg-red-500/10 p-2 whitespace-pre-wrap"
                            >{{ json(c.before) }}</pre>
                        <pre
                            class="max-h-48 overflow-auto rounded bg-green-500/10 p-2 whitespace-pre-wrap"
                            >{{ json(c.after) }}</pre>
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
