<script setup lang="ts">
import { Wrench } from '@lucide/vue';
import ClampedBlock from '@/components/factory/ClampedBlock.vue';
import MarkdownContent from '@/components/factory/MarkdownContent.vue';
import type { TeamNote } from '@/types/factory';

// News from a team conversation, one card per message: who wrote to whom, what they said, and underneath, what they
// really did before sending it, from the record. A message with no reading behind it is marked, so a guess reads as one.
defineProps<{
    notes: TeamNote[];
    room: string | null;
    lines?: number;
}>();
const emit = defineEmits<{ open: [room: string] }>();
</script>

<template>
    <div class="space-y-2">
        <article
            v-for="(n, i) in notes"
            :key="i"
            class="overflow-hidden rounded-lg border bg-muted/40"
            data-testid="team-note"
        >
            <header
                class="flex items-center justify-between gap-2 border-b px-3 py-1.5 text-xs"
            >
                <span
                    ><span class="font-semibold text-foreground">{{
                        n.from
                    }}</span>
                    <span class="text-muted-foreground">
                        → {{ n.to }}</span
                    ></span
                >
                <button
                    v-if="room && i === 0"
                    type="button"
                    class="text-muted-foreground underline-offset-2 hover:text-foreground hover:underline"
                    @click="emit('open', room)"
                >
                    Open {{ room }}
                </button>
            </header>
            <div class="px-3 py-2 leading-relaxed">
                <ClampedBlock :lines="lines ?? 0">
                    <MarkdownContent :source="n.text" />
                </ClampedBlock>
            </div>
            <footer
                v-if="n.tools || n.unchecked"
                class="flex items-center gap-1.5 border-t px-3 py-1.5 text-xs"
                :class="
                    n.unchecked
                        ? 'text-amber-700 dark:text-amber-400'
                        : 'text-muted-foreground'
                "
                :title="
                    n.unchecked
                        ? 'It read nothing before writing this, so what it says about the project is unchecked.'
                        : 'What it did before sending this, from the record'
                "
            >
                <Wrench class="size-3 shrink-0" />
                <span
                    >{{ n.tools ?? 'no tools'
                    }}<template v-if="n.read"> · {{ n.read }}</template></span
                >
            </footer>
        </article>
    </div>
</template>
