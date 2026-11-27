<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Check, Trash2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { confirmAction } from '@/composables/useConfirm';
import { ago } from '@/lib/time';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Factories', href: '/factories' }],
    },
});

type FactoryCard = {
    uuid: string;
    name: string;
    mission: string | null;
    /** The server's meta-factory, which builds the other factories. */
    meta: boolean;
    state: 'live' | 'not-live' | 'retired';
    /** The team's names, the lead first. */
    team: string[];
    /** The blueprint it started from, by name. */
    from: string | null;
    /** Questions and approvals waiting on the person there. */
    waiting: number;
    /** Where the oldest of them is: the agent that asked, in its conversation. */
    waiting_href: string | null;
    active_at: string | null;
};
type ProjectGroup = {
    id: number;
    name: string;
    owner: boolean;
    factories: FactoryCard[];
};

type TemplateOption = {
    key: string;
    name: string;
    description: string;
    /** The team it starts with, the lead first. */
    team: string[];
};

const props = defineProps<{
    projects: ProjectGroup[];
    /** Teams a factory can start from, besides a lead alone. */
    templates?: TemplateOption[];
}>();

// The page reads top down: what waits on the person, the team builder, the projects that have teams, then the projects
// that have none yet on one line, so empty projects do not push the teams off the screen.
const meta = computed(() =>
    props.projects
        .flatMap((p) => p.factories.map((f) => ({ ...f, project: p })))
        .find((f) => f.meta),
);
const working = computed(() =>
    props.projects
        .map((p) => ({ ...p, factories: p.factories.filter((f) => !f.meta) }))
        .filter((p) => p.factories.length),
);
const teamless = computed(() =>
    props.projects.filter((p) => !p.factories.some((f) => !f.meta)),
);
const waiting = computed(() =>
    props.projects
        .flatMap((p) => p.factories)
        .filter((f) => f.waiting > 0),
);
const STATE: Record<FactoryCard['state'], { label: string; title: string; class: string }> = {
    live: { label: 'Live', title: 'It runs work and its scheduled jobs.', class: 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400' },
    'not-live': { label: 'Not live yet', title: 'You can talk to its lead. It runs no work until you press Go Live in it.', class: 'bg-amber-500/15 text-amber-700 dark:text-amber-400' },
    retired: { label: 'Retired', title: 'It runs nothing. Restore it to use it again.', class: 'bg-muted text-muted-foreground' },
};

// The project a new factory is being made in. null while the form is closed.
const creatingIn = ref<ProjectGroup | null>(null);
const form = ref({ name: '', template: '' });
const saving = ref(false);

const startCreate = (project: ProjectGroup) => {
    form.value = { name: '', template: '' };
    search.value = '';
    creatingIn.value = project;
};

// What a new factory starts from: an empty factory (its lead alone), or a team from a blueprint. With many blueprints the
// list is searched by name, team or what it is for.
const search = ref('');
const EMPTY: TemplateOption = {
    key: '',
    name: 'Empty factory',
    description: 'A lead alone. Add members as the work needs them.',
    team: ['Lead'],
};
const options = computed(() => {
    const q = search.value.trim().toLowerCase();
    const all = [EMPTY, ...(props.templates ?? [])];

    return q
        ? all.filter((t) =>
              [t.name, t.description, ...t.team]
                  .join(' ')
                  .toLowerCase()
                  .includes(q),
          )
        : all;
});

const create = () => {
    if (!creatingIn.value) return;
    saving.value = true;
    router.post(
        `/projects/${creatingIn.value.id}/factories`,
        {
            name: form.value.name,
            template: form.value.template || null,
        },
        {
            onError: (errors) =>
                toast.error(
                    String(
                        Object.values(errors)[0] ??
                            'Could not create the factory.',
                    ),
                ),
            onFinish: () => (saving.value = false),
        },
    );
};

// Removing a project takes its factories with it, so the dialog says what goes and what stays.
const removeProject = async (project: ProjectGroup) => {
    const count = project.factories.length;
    const ok = await confirmAction({
        title: `Remove the project "${project.name}"?`,
        description:
            (count
                ? `This permanently deletes its ${count === 1 ? 'factory' : `${count} factories`} (${project.factories.map((f) => f.name).join(', ')}) with their agents, conversations, work items, runs, pages and history, `
                : 'This permanently deletes it ') +
            "and the server's copy of its code. Your project folder on disk is not touched. It cannot be undone.",
        confirmLabel: 'Remove project',
        destructive: true,
    });
    if (!ok) return;
    router.delete(`/projects/${project.id}`, {
        preserveScroll: true,
        onSuccess: () => toast.success(`"${project.name}" was removed.`),
        onError: (errors) =>
            toast.error(
                String(
                    Object.values(errors)[0] ?? 'Could not remove the project.',
                ),
            ),
    });
};

const remove = async (factory: FactoryCard) => {
    const ok = await confirmAction({
        title: `Delete "${factory.name}"?`,
        description:
            'This permanently deletes the factory with its agents, conversations, work items, runs, pages and history. It cannot be undone.',
        confirmLabel: 'Delete factory',
        destructive: true,
    });
    if (!ok) return;
    router.delete(`/factories/${factory.uuid}`, {
        preserveScroll: true,
        onSuccess: () => toast.success(`"${factory.name}" was deleted.`),
        onError: (errors) =>
            toast.error(
                String(
                    Object.values(errors)[0] ?? 'Could not delete the factory.',
                ),
            ),
    });
};
</script>

<template>
    <Head title="Factories" />

    <div class="flex flex-col gap-8 p-6">
        <header class="max-w-3xl space-y-1">
            <h1 class="text-xl font-semibold">Factories</h1>
            <p class="text-sm text-muted-foreground">
                A factory is a team of AI agents working on one project: a
                lead you talk to, and members who each own part of the work.
                Open one to give its lead work.
            </p>
        </header>

        <p v-if="!projects.length" class="text-muted-foreground">
            No projects yet. Run <code>factory init</code> in a project to
            register it. After that you can create factories here.
        </p>

        <section
            v-if="waiting.length"
            class="rounded-lg border border-amber-500/50 p-3 text-sm"
            data-testid="waiting-on-you"
        >
            <span class="font-medium">Waiting on you:</span>
            <template v-for="(f, i) in waiting" :key="f.uuid">
                <span v-if="i" class="text-muted-foreground">, </span>
                <Link
                    :href="f.waiting_href ?? `/factories/${f.uuid}`"
                    class="underline"
                    >{{ f.name }} ({{ f.waiting }})</Link
                >
            </template>
        </section>

        <section v-if="meta" class="space-y-2" data-testid="team-builder">
            <h2 class="text-sm font-medium text-muted-foreground">
                Team builder
            </h2>
            <Link
                :href="`/factories/${meta.uuid}`"
                class="block max-w-3xl rounded-lg border p-4 transition hover:bg-muted"
            >
                <div class="font-medium">{{ meta.name }}</div>
                <p class="mt-1 text-sm text-muted-foreground">
                    Go here to create a new team or change how teams are set
                    up (their blueprints). Your day-to-day work happens in the
                    teams below.
                </p>
            </Link>
        </section>

        <section
            v-for="project in working"
            :key="project.id"
            class="flex flex-col gap-3"
        >
            <div class="flex items-center justify-between gap-3">
                <h2 class="text-lg font-semibold">
                    {{ project.name }}
                    <span class="text-sm font-normal text-muted-foreground"
                        >project</span
                    >
                </h2>
                <span class="flex gap-2">
                    <Button
                        v-if="project.owner && !project.factories.some((f) => f.meta) && !(meta && meta.project.id === project.id)"
                        size="sm"
                        variant="ghost"
                        class="text-muted-foreground hover:text-destructive"
                        :data-testid="`remove-project-${project.id}`"
                        @click="removeProject(project)"
                        >Remove project</Button
                    >
                    <Button
                        size="sm"
                        variant="outline"
                        @click="startCreate(project)"
                        >New factory</Button
                    >
                </span>
            </div>
            <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                <div
                    v-for="factory in project.factories"
                    :key="factory.uuid"
                    class="group relative rounded-lg border transition hover:bg-muted"
                    :data-testid="`factory-${factory.uuid}`"
                >
                    <Link
                        :href="`/factories/${factory.uuid}`"
                        class="block space-y-2 p-4"
                    >
                        <div class="flex items-center gap-2 pr-8">
                            <span class="font-medium">{{ factory.name }}</span>
                            <span
                                class="rounded px-1.5 py-0.5 text-xs font-medium"
                                :class="STATE[factory.state].class"
                                :title="STATE[factory.state].title"
                                >{{ STATE[factory.state].label }}</span
                            >
                            <button
                                v-if="factory.waiting"
                                type="button"
                                class="rounded bg-amber-500/20 px-1.5 py-0.5 text-xs font-medium text-amber-700 underline-offset-2 hover:underline dark:text-amber-400"
                                title="Go to what is waiting on you"
                                :data-testid="`waiting-${factory.uuid}`"
                                @click.prevent.stop="router.visit(factory.waiting_href ?? `/factories/${factory.uuid}`)"
                            >
                                {{ factory.waiting }} waiting on you
                            </button>
                        </div>
                        <p
                            v-if="factory.mission"
                            class="line-clamp-2 text-sm"
                            :title="factory.mission"
                        >
                            {{ factory.mission }}
                        </p>
                        <p
                            v-if="factory.team.length"
                            class="text-xs text-muted-foreground"
                        >
                            Team: {{ factory.team.join(', ') }}
                        </p>
                        <p class="text-xs text-muted-foreground">
                            <span v-if="factory.from"
                                >Made from {{ factory.from }}</span
                            >
                            <span v-if="factory.from && factory.active_at">
                                ·
                            </span>
                            <span v-if="factory.active_at"
                                >Active
                                {{
                                    ago(factory.active_at) === 'now'
                                        ? 'just now'
                                        : `${ago(factory.active_at)} ago`
                                }}</span
                            >
                        </p>
                    </Link>
                    <button
                        v-if="project.owner"
                        type="button"
                        class="absolute top-3 right-3 rounded-md p-1.5 text-muted-foreground opacity-0 transition group-hover:opacity-100 hover:bg-background hover:text-destructive focus-visible:opacity-100"
                        :aria-label="`Delete ${factory.name}`"
                        :title="`Delete ${factory.name}`"
                        @click="remove(factory)"
                    >
                        <Trash2 class="size-4" />
                    </button>
                </div>
            </div>
        </section>

        <section
            v-if="teamless.length"
            class="space-y-2"
            data-testid="teamless-projects"
        >
            <h2 class="text-sm font-medium text-muted-foreground">
                Projects with no team yet
            </h2>
            <ul class="flex flex-wrap gap-2">
                <li
                    v-for="project in teamless"
                    :key="project.id"
                    class="flex items-center gap-2 rounded-md border px-3 py-1.5 text-sm"
                >
                    {{ project.name }}
                    <Button
                        size="sm"
                        variant="ghost"
                        class="h-6 px-2"
                        @click="startCreate(project)"
                        >Start a team</Button
                    >
                    <button
                        v-if="project.owner && !(meta && meta.project.id === project.id)"
                        type="button"
                        class="rounded p-0.5 text-muted-foreground hover:text-destructive"
                        :aria-label="`Remove the project ${project.name}`"
                        :title="`Remove the project ${project.name}`"
                        @click="removeProject(project)"
                    >
                        <Trash2 class="size-3.5" />
                    </button>
                </li>
            </ul>
        </section>

        <Dialog
            :open="!!creatingIn"
            @update:open="(open: boolean) => !open && (creatingIn = null)"
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>New factory</DialogTitle>
                    <DialogDescription
                        >In {{ creatingIn?.name }}. Pick the team it starts
                        with. You can change its members once it is
                        open.</DialogDescription
                    >
                </DialogHeader>
                <form class="min-w-0 space-y-3 text-sm" @submit.prevent="create">
                    <label class="block"
                        >Name
                        <span class="text-xs text-muted-foreground"
                            >(optional)</span
                        >
                        <input
                            v-model="form.name"
                            maxlength="255"
                            autocomplete="off"
                            placeholder="Leave empty to name it after its team"
                            class="mt-1 w-full rounded-md border bg-background px-2 py-1"
                        />
                    </label>
                    <div class="min-w-0 space-y-1.5">
                        <div class="flex items-center justify-between gap-2">
                            <span>Start from</span>
                            <input
                                v-if="(templates?.length ?? 0) > 5"
                                v-model="search"
                                type="search"
                                placeholder="Search teams"
                                aria-label="Search teams"
                                class="w-40 rounded-md border bg-background px-2 py-0.5 text-xs"
                            />
                        </div>
                        <ul
                            class="max-h-72 min-w-0 divide-y overflow-x-hidden overflow-y-auto rounded-md border"
                            role="radiogroup"
                            aria-label="Start from"
                        >
                            <li v-for="t in options" :key="t.key">
                                <button
                                    type="button"
                                    role="radio"
                                    :aria-checked="form.template === t.key"
                                    class="flex w-full items-start gap-2 px-3 py-2 text-left hover:bg-muted"
                                    :class="{
                                        'bg-primary/10': form.template === t.key,
                                    }"
                                    :title="t.description"
                                    :data-testid="`template-${t.key || 'empty'}`"
                                    @click="form.template = t.key"
                                >
                                    <span class="min-w-0 flex-1">
                                        <span class="font-medium">{{
                                            t.name
                                        }}</span>
                                        <span
                                            class="block truncate text-xs text-muted-foreground"
                                            >{{ t.team.join(', ') }}</span
                                        >
                                        <span
                                            class="block truncate text-xs text-muted-foreground"
                                            >{{ t.description }}</span
                                        >
                                    </span>
                                    <Check
                                        v-if="form.template === t.key"
                                        class="mt-0.5 size-4 shrink-0 text-primary"
                                    />
                                </button>
                            </li>
                            <li
                                v-if="!options.length"
                                class="px-3 py-2 text-xs text-muted-foreground"
                            >
                                No team matches "{{ search }}".
                            </li>
                        </ul>
                    </div>
                    <div class="flex gap-2">
                        <Button
                            type="submit"
                            :disabled="saving"
                            >Create factory</Button
                        >
                        <Button
                            type="button"
                            variant="ghost"
                            @click="creatingIn = null"
                            >Cancel</Button
                        >
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>
