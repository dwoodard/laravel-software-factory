<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Factories', href: '/factories' }],
    },
});

defineProps<{
    projects: {
        name: string;
        factories: { uuid: string; name: string; mission: string | null; lifecycle: string; status: string }[];
    }[];
}>();
</script>

<template>
    <Head title="Factories" />

    <div class="flex flex-col gap-8 p-6">
        <p v-if="!projects.length" class="text-muted-foreground">
            No projects yet. Run <code>factory init</code> in a project, then <code>factory factory create &lt;name&gt;</code>.
        </p>

        <section v-for="project in projects" :key="project.name" class="flex flex-col gap-3">
            <h2 class="text-lg font-semibold">{{ project.name }}</h2>
            <p v-if="!project.factories.length" class="text-sm text-muted-foreground">No factories yet.</p>
            <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                <Link
                    v-for="factory in project.factories"
                    :key="factory.uuid"
                    :href="`/factories/${factory.uuid}`"
                    class="rounded-lg border p-4 transition hover:bg-muted"
                >
                    <div class="font-medium">{{ factory.name }}</div>
                    <div class="text-xs text-muted-foreground">{{ factory.lifecycle }} · {{ factory.status }}</div>
                    <p v-if="factory.mission" class="mt-2 text-sm">{{ factory.mission }}</p>
                </Link>
            </div>
        </section>
    </div>
</template>
