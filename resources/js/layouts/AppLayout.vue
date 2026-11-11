<script setup lang="ts">
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import GlobalCommandPalette from '@/components/GlobalCommandPalette.vue';
import GlobalSettings from '@/components/GlobalSettings.vue';
import AppLayout from '@/layouts/app/AppSidebarLayout.vue';
import type { BreadcrumbItem } from '@/types';

const { breadcrumbs = [] } = defineProps<{
    breadcrumbs?: BreadcrumbItem[];
}>();
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <slot />
    </AppLayout>
    <GlobalCommandPalette />
    <GlobalSettings />
    <ConfirmDialog />
</template>
