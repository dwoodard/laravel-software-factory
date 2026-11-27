<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { describeCron } from '@/lib/cron';

const form = defineModel<{ name: string; schedule: string; prompt: string }>({
    required: true,
});

defineProps<{
    submitLabel: string;
    disabled: boolean;
    error?: string;
}>();

const emit = defineEmits<{ submit: []; cancel: [] }>();
</script>

<template>
    <form class="space-y-2" @submit.prevent="emit('submit')">
        <input
            v-model="form.name"
            placeholder="Name"
            aria-label="Name"
            class="w-full rounded-md border bg-background px-2 py-1"
            required
        />
        <input
            v-model="form.schedule"
            placeholder="Cron expression"
            aria-label="Cron expression"
            class="w-full rounded-md border bg-background px-2 py-1 font-mono"
            required
        />
        <p class="text-xs text-muted-foreground">
            {{
                describeCron(form.schedule) ??
                'A cron expression: minute, hour, day of the month, month, day of the week.'
            }}
        </p>
        <textarea
            v-model="form.prompt"
            rows="3"
            placeholder="Prompt"
            aria-label="Prompt"
            class="w-full rounded-md border bg-background px-2 py-1"
            required
        />
        <p v-if="error" class="text-destructive">{{ error }}</p>
        <div class="flex gap-2">
            <Button type="submit" size="sm" :disabled="disabled">{{
                submitLabel
            }}</Button>
            <Button
                type="button"
                size="sm"
                variant="ghost"
                @click="emit('cancel')"
                >Cancel</Button
            >
        </div>
    </form>
</template>
