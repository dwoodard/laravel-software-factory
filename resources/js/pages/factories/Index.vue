<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Trash2 } from '@lucide/vue';
import { ref } from 'vue';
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

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Factories', href: '/factories' }],
    },
});

type FactoryCard = {
    uuid: string;
    name: string;
    mission: string | null;
    lifecycle: string;
    status: string;
};
type ProjectGroup = {
    id: number;
    name: string;
    owner: boolean;
    factories: FactoryCard[];
};

type TemplateOption = { key: string; name: string; description: string };

defineProps<{
    projects: ProjectGroup[];
    /** Teams a factory can start from, besides a lead alone. */
    templates?: TemplateOption[];
}>();

// The project a new factory is being made in. null while the form is closed.
const creatingIn = ref<ProjectGroup | null>(null);
const form = ref({ name: '', template: '' });
const saving = ref(false);

const startCreate = (project: ProjectGroup) => {
    form.value = { name: '', template: '' };
    creatingIn.value = project;
};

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
        <p v-if="!projects.length" class="text-muted-foreground">
            No projects yet. Run <code>factory init</code> in a project to
            register it. After that you can create factories here.
        </p>

        <section
            v-for="project in projects"
            :key="project.id"
            class="flex flex-col gap-3"
        >
            <div class="flex items-center justify-between gap-3">
                <h2 class="text-lg font-semibold">{{ project.name }}</h2>
                <Button
                    size="sm"
                    variant="outline"
                    @click="startCreate(project)"
                    >New factory</Button
                >
            </div>
            <p
                v-if="!project.factories.length"
                class="text-sm text-muted-foreground"
            >
                No factories yet.
            </p>
            <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                <div
                    v-for="factory in project.factories"
                    :key="factory.uuid"
                    class="group relative rounded-lg border transition hover:bg-muted"
                >
                    <Link
                        :href="`/factories/${factory.uuid}`"
                        class="block p-4"
                    >
                        <div class="pr-8 font-medium">{{ factory.name }}</div>
                        <div class="text-xs text-muted-foreground">
                            {{ factory.lifecycle }} · {{ factory.status }}
                        </div>
                        <p v-if="factory.mission" class="mt-2 text-sm">
                            {{ factory.mission }}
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

        <Dialog
            :open="!!creatingIn"
            @update:open="(open: boolean) => !open && (creatingIn = null)"
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>New factory</DialogTitle>
                    <DialogDescription
                        >In {{ creatingIn?.name }}. It starts with a lead agent,
                        or with a ready team. You can add members to its team
                        once it is open.</DialogDescription
                    >
                </DialogHeader>
                <form class="space-y-3 text-sm" @submit.prevent="create">
                    <label class="block"
                        >Name
                        <span class="text-xs text-muted-foreground"
                            >(optional)</span
                        >
                        <input
                            v-model="form.name"
                            maxlength="255"
                            autocomplete="off"
                            placeholder="Leave empty to name it after its template"
                            class="mt-1 w-full rounded-md border bg-background px-2 py-1"
                        />
                    </label>
                    <fieldset v-if="templates?.length" class="space-y-1">
                        <legend>Start from</legend>
                        <label
                            class="flex cursor-pointer items-start gap-2 rounded-md border p-2"
                            :class="{ 'border-primary': !form.template }"
                        >
                            <input
                                v-model="form.template"
                                type="radio"
                                value=""
                                class="mt-1"
                            />
                            <span
                                ><span class="font-medium">Lead only</span>
                                <span
                                    class="block text-xs text-muted-foreground"
                                    >One lead agent. Add members as the work
                                    needs them.</span
                                ></span
                            >
                        </label>
                        <label
                            v-for="t in templates"
                            :key="t.key"
                            class="flex cursor-pointer items-start gap-2 rounded-md border p-2"
                            :class="{
                                'border-primary': form.template === t.key,
                            }"
                            :data-testid="`template-${t.key}`"
                        >
                            <input
                                v-model="form.template"
                                type="radio"
                                :value="t.key"
                                class="mt-1"
                            />
                            <span
                                ><span class="font-medium">{{ t.name }}</span>
                                <span
                                    class="block text-xs text-muted-foreground"
                                    >{{ t.description }}</span
                                ></span
                            >
                        </label>
                    </fieldset>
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
