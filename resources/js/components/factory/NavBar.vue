<script setup lang="ts">
import { computed, inject } from 'vue';
import { NAV_CONTEXT, useNavBars } from '@/composables/useNavBars';
import { costLabel, costTitle } from '@/lib/cost';
import type { BarId } from '@/lib/navbars';
import { SPACER, navItem, settingsTabOf } from '@/lib/navbars';

/** One editable bar: its fixed title in the slot, then the items a person put after it in Settings, Nav Bars. */
const props = defineProps<{ bar: BarId }>();

const { itemsOf } = useNavBars();
const nav = inject(NAV_CONTEXT, null);
const ctx = computed(() => nav?.value ?? null);
const items = computed(() => itemsOf(props.bar));

const turn = computed(
    () =>
        ({ thinking: 'working…', stopping: 'stopping…', failed: 'failed' })[
            ctx.value?.turnStatus ?? ''
        ] ?? 'idle',
);
</script>

<template>
    <div class="flex min-w-0 items-center gap-3" :data-testid="`navbar-${bar}`">
        <slot name="title" />
        <template v-if="ctx">
            <template v-for="(id, i) in items" :key="`${id}-${i}`">
                <span v-if="id === SPACER" class="flex-1" aria-hidden="true" />

                <span
                    v-else-if="id === 'team-status'"
                    class="flex min-w-0 shrink-0 items-center gap-1.5 rounded border px-2 py-0.5 text-xs text-muted-foreground"
                    data-testid="team-status"
                >
                    <span
                        class="size-1.5 rounded-full"
                        :class="
                            ctx.working.length
                                ? 'animate-pulse bg-emerald-500'
                                : 'bg-muted-foreground/50'
                        "
                    />
                    <span class="text-foreground">{{
                        ctx.working.length
                            ? `Working: ${ctx.working.map((m) => m.name).join(', ')}`
                            : ctx.runningJob
                              ? ''
                              : 'Idle'
                    }}</span>
                    <a
                        v-if="ctx.runningJob"
                        :href="ctx.runningJob.href"
                        :title="ctx.runningJob.detail"
                        class="flex items-center gap-1 text-foreground hover:underline"
                        data-testid="running-job"
                        ><span
                            class="size-2.5 animate-spin rounded-full border border-current border-t-transparent"
                        />Job: {{ ctx.runningJob.name }}</a
                    >
                    <span
                        v-if="ctx.needsYou"
                        class="font-medium text-amber-600"
                        data-testid="needs-you"
                        >· {{ ctx.needsYou.name }} needs you{{
                            ctx.needsYou.text ? `: ${ctx.needsYou.text}` : ''
                        }}</span
                    >
                    <span
                        v-else-if="ctx.said && ctx.said.state !== 'idle'"
                        class="max-w-64 truncate"
                        :title="ctx.said.text ?? undefined"
                        data-testid="agent-status"
                        >· {{ ctx.said.state
                        }}{{ ctx.said.text ? `: ${ctx.said.text}` : '' }}</span
                    >
                    <span
                        v-if="ctx.nextJob"
                        :title="`Scheduled job: ${ctx.nextJob.name}`"
                        >· {{ ctx.nextJob.name }} in {{ ctx.nextJob.in }}</span
                    >
                </span>

                <span
                    v-else-if="id === 'turn-status'"
                    class="shrink-0 text-xs text-muted-foreground"
                    >{{ turn }}</span
                >

                <span
                    v-else-if="id === 'spend-today'"
                    class="shrink-0 text-xs text-foreground"
                    :title="
                        costTitle(ctx.cost.tokens, ctx.cost.unpriced_tokens)
                    "
                    data-testid="cost-today"
                    >{{
                        costLabel(ctx.cost.total, ctx.cost.unpriced_tokens)
                    }}</span
                >

                <span
                    v-else-if="id === 'tokens-today'"
                    class="shrink-0 text-xs text-muted-foreground"
                    >{{ ctx.cost.tokens.toLocaleString() }} tokens today</span
                >

                <span
                    v-else-if="id === 'context' && ctx.context"
                    class="shrink-0 text-xs text-muted-foreground"
                    :title="`${ctx.context.tokens.toLocaleString()} of ${ctx.context.window.toLocaleString()} tokens`"
                    >{{ ctx.context.pct }}% context</span
                >

                <span
                    v-else-if="id === 'next-job' && ctx.nextJob"
                    class="shrink-0 text-xs text-muted-foreground"
                    >{{ ctx.nextJob.name }} in {{ ctx.nextJob.in }}</span
                >

                <button
                    v-else-if="id === 'waiting' && ctx.waiting"
                    type="button"
                    class="shrink-0 text-xs font-medium text-amber-600 underline"
                    @click="ctx.reviewWaiting()"
                >
                    {{ ctx.waiting }} waiting for you
                </button>

                <span
                    v-else-if="id === 'panel-toggles'"
                    class="flex shrink-0 items-center gap-1 text-xs"
                >
                    <button
                        v-for="[which, key, label] in [
                            ['list', '[', 'Resources'],
                            ['focus', '\\', 'Focus'],
                            ['agent', ']', 'Agent'],
                        ] as const"
                        :key="which"
                        type="button"
                        class="rounded border px-1.5 py-0.5"
                        :class="
                            ctx.panels[which]
                                ? 'bg-muted text-foreground'
                                : 'text-muted-foreground'
                        "
                        :aria-pressed="ctx.panels[which]"
                        :title="`Show or hide the ${label.toLowerCase()} pane (${key})`"
                        @click="ctx.togglePanel(which)"
                    >
                        {{ label }}
                    </button>
                </span>

                <button
                    v-else-if="id === 'unselect'"
                    type="button"
                    class="shrink-0 text-xs text-muted-foreground underline disabled:no-underline disabled:opacity-50"
                    :disabled="!ctx.somethingOpen"
                    @click="ctx.unselect()"
                >
                    Unselect page
                </button>

                <button
                    v-else-if="id === 'switch-agent'"
                    type="button"
                    class="shrink-0 text-xs text-muted-foreground underline"
                    @click="ctx.openTeam()"
                >
                    Switch agent (`)
                </button>

                <button
                    v-else-if="id === 'new-conversation'"
                    type="button"
                    class="shrink-0 text-xs text-muted-foreground underline disabled:no-underline disabled:opacity-50"
                    :disabled="!ctx.hasAgent"
                    @click="ctx.newConversation()"
                >
                    New conversation
                </button>

                <button
                    v-else-if="id === 'compact'"
                    type="button"
                    class="shrink-0 text-xs text-muted-foreground underline disabled:no-underline disabled:opacity-50"
                    :disabled="!ctx.hasConversation"
                    @click="ctx.compact()"
                >
                    Compact now
                </button>

                <button
                    v-else-if="id === 'commands'"
                    type="button"
                    class="shrink-0 text-xs text-muted-foreground underline"
                    @click="ctx.openPalette()"
                >
                    Commands (⌘K)
                </button>

                <button
                    v-else-if="id === 'settings'"
                    type="button"
                    class="shrink-0 text-xs text-muted-foreground underline"
                    @click="ctx.openSettings()"
                >
                    Settings (⌘,)
                </button>

                <button
                    v-else-if="settingsTabOf(id)"
                    type="button"
                    class="shrink-0 text-xs text-muted-foreground underline"
                    @click="ctx.openSettings(settingsTabOf(id)!)"
                >
                    {{ navItem(id)?.label.replace(/ settings$/, '') }}
                </button>
            </template>
        </template>
    </div>
</template>
