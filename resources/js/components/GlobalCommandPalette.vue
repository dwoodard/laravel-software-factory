<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { useEventListener } from '@vueuse/core';
import { computed } from 'vue';
import CommandPalette from '@/components/factory/CommandPalette.vue';
import { useCommandPalette } from '@/composables/useCommandPalette';
import type { Command } from '@/lib/palette';

const { open, toggle, pageCommands } = useCommandPalette();
const page = usePage();

// Cmd+K (Ctrl+K elsewhere) works on every page, including while typing in a field.
useEventListener(window, 'keydown', (e: KeyboardEvent) => {
    if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        toggle();
    }
});

const go = (url: string) => () => router.get(url);

const commands = computed<Command[]>(() => {
    const links = (page.props.factoryLinks ?? []) as {
        uuid: string;
        name: string;
        project: string;
    }[];

    return [
        ...pageCommands.value,
        {
            id: 'go:factories',
            group: 'Go to',
            label: 'All factories',
            run: go('/factories'),
        },
        ...links.map((f) => ({
            id: `factory:${f.uuid}`,
            group: 'Factory',
            label: `${f.name} (${f.project})`,
            run: go(`/factories/${f.uuid}`),
        })),
        {
            id: 'go:profile',
            group: 'Settings',
            label: 'Profile',
            run: go('/settings/profile'),
        },
        {
            id: 'go:security',
            group: 'Settings',
            label: 'Security',
            run: go('/settings/security'),
        },
        {
            id: 'go:appearance',
            group: 'Settings',
            label: 'Appearance and theme',
            run: go('/settings/appearance'),
        },
    ];
});
</script>

<template>
    <CommandPalette v-model:open="open" :commands="commands" />
</template>
