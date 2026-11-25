<script setup lang="ts">
import { ago } from '@/lib/time';
import { useEventListener } from '@vueuse/core';
import { router } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import { Trash2 } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { confirmAction } from '@/composables/useConfirm';
import { costLabel, costTitle } from '@/lib/cost';
import { plainTitle } from '@/lib/markdown';
import type { MemberPreset, TeamMember } from '@/types/factory';

const open = defineModel<boolean>('open', { required: true });
// Set by the page when the switcher was opened by pressing the backtick. Cleared once the key is released.
const held = defineModel<boolean>('held', { default: false });

const props = defineProps<{
    base: string;
    factoryName: string;
    team: TeamMember[];
    limit: number;
    presets: MemberPreset[];
    canManage: boolean;
}>();
const emit = defineEmits<{ select: [handle: string] }>();

// The status an agent set for itself. Needing the person is the one that stands out.
const statusLabel = (state: string) =>
    state === 'needs-person'
        ? 'Needs you'
        : state.charAt(0).toUpperCase() + state.slice(1);
const statusDot = (state: string) =>
    ({
        working: 'bg-emerald-500',
        waiting: 'bg-sky-500',
        'needs-person': 'bg-amber-500',
        done: 'bg-primary',
    })[state] ?? 'bg-muted-foreground/50';

// One colour per place on the team, so an agent looks the same in the chip, the dots and its card.
const COLORS = [
    '#f472b6',
    '#2dd4bf',
    '#60a5fa',
    '#a78bfa',
    '#fbbf24',
    '#34d399',
    '#fb923c',
    '#22d3ee',
    '#e879f9',
];
const color = (index: number) => COLORS[index % COLORS.length];

const current = computed(() =>
    Math.max(
        0,
        props.team.findIndex((m) => m.current),
    ),
);
const at = ref(0);
const cards = ref<HTMLElement[]>([]);
const adding = ref(false);
const form = ref({ preset: '', name: '', lane: '' });
const preset = computed(
    () => props.presets.find((p) => p.key === form.value.preset) ?? null,
);
const members = computed(
    () => props.team.filter((m) => m.role !== 'lead').length,
);

watch(open, (isOpen) => {
    if (!isOpen) return;
    at.value = current.value;
    adding.value = false;
    void nextTick(() => cards.value[at.value]?.focus());
});

// Releasing the backtick that opened the switcher selects the highlighted agent, like an app switcher.
useEventListener(window, 'keyup', (e: KeyboardEvent) => {
    if (!held.value || e.code !== 'Backquote') return;
    held.value = false;
    if (open.value) pick(at.value);
});
watch(open, (isOpen) => !isOpen && (held.value = false));

const move = (by: number) => {
    at.value = (at.value + by + props.team.length) % props.team.length;
    cards.value[at.value]?.focus();
};
const pick = (index: number) => {
    const member = props.team[index];
    if (!member) return;
    open.value = false;
    if (!member.current) emit('select', member.handle);
};

// Keys stop here so the page's own hotkeys (page numbers, settings letters) stay quiet while the team is open.
function onKey(e: KeyboardEvent) {
    if (e.key === 'Escape') return;
    e.stopPropagation();
    if (
        ['INPUT', 'TEXTAREA'].includes((e.target as HTMLElement).tagName) ||
        e.metaKey ||
        e.ctrlKey ||
        e.altKey
    )
        return;

    if (e.key === 'ArrowRight' || e.key === 'ArrowDown') move(1);
    else if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') move(-1);
    else if (e.key === 'Enter') pick(at.value);
    else if (/^[1-9]$/.test(e.key)) pick(Number(e.key) - 1);
    else if (e.key === '`' || e.key === '~') {
        // Holding the key repeats it. Only a fresh press closes.
        if (!e.repeat) open.value = false;
    } else return;

    e.preventDefault();
}

const remove = async (member: TeamMember) => {
    const ok = await confirmAction({
        title: `Remove ${member.name} from the team?`,
        description:
            'The member is deleted for good. Its conversations are kept and show with the lead.',
        confirmLabel: 'Remove member',
        destructive: true,
    });
    if (!ok) return;
    router.delete(`${props.base}/team/${member.handle}`, {
        onSuccess: () =>
            toast.success(`${member.name} was removed from the team.`),
        onError: (errors) =>
            toast.error(
                String(
                    Object.values(errors)[0] ?? 'Could not remove the member.',
                ),
            ),
    });
};

const add = () =>
    router.post(`${props.base}/team`, form.value, {
        onSuccess: () => {
            toast.success(
                `${form.value.name.trim() || preset.value?.name || 'A member'} joined the team.`,
            );
            form.value = { preset: '', name: '', lane: '' };
            open.value = false;
        },
        onError: (errors) =>
            toast.error(
                String(Object.values(errors)[0] ?? 'Could not add a member.'),
            ),
    });
</script>

<template>
    <button
        type="button"
        class="flex items-center gap-2 rounded-md border px-1.5 py-0.5 hover:bg-muted"
        title="Switch agent (`)"
        aria-label="Switch agent"
        data-testid="team-switcher"
        @click="open = true"
    >
        <span
            class="rounded px-1.5 py-0.5 text-xs font-semibold text-black"
            :style="{ backgroundColor: color(current) }"
            >{{ team[current]?.name ?? 'No agent' }}</span
        >
        <span class="flex items-center gap-1" aria-hidden="true">
            <span
                v-for="(m, i) in team"
                :key="m.handle"
                class="size-2 rounded-full border"
                :class="{ 'animate-pulse': m.working }"
                :style="{
                    borderColor: color(i),
                    backgroundColor:
                        m.current || m.working ? color(i) : 'transparent',
                }"
            />
        </span>
    </button>

    <Dialog v-model:open="open">
        <DialogContent
            class="max-h-[85vh] w-[min(40rem,95vw)] max-w-none gap-3 overflow-y-auto sm:max-w-none"
            @keydown="onKey"
            @open-auto-focus.prevent
        >
            <div>
                <p
                    class="text-[11px] font-medium tracking-wider text-muted-foreground uppercase"
                >
                    Agent team
                </p>
                <DialogTitle>{{ factoryName }}</DialogTitle>
                <DialogDescription
                    class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs"
                >
                    <kbd class="rounded border px-1 font-mono">↑</kbd
                    ><kbd class="rounded border px-1 font-mono">↓</kbd> move
                    <kbd class="rounded border px-1 font-mono">Enter</kbd> open
                    <template v-if="team.length > 1"
                        ><kbd class="rounded border px-1 font-mono">1</kbd> to
                        <kbd class="rounded border px-1 font-mono">{{
                            Math.min(9, team.length)
                        }}</kbd>
                        open an agent</template
                    >
                    <kbd class="rounded border px-1 font-mono">Esc</kbd> close
                    <span class="text-muted-foreground/80"
                        >Hold
                        <kbd class="rounded border px-1 font-mono">`</kbd>,
                        move, release to switch</span
                    >
                </DialogDescription>
            </div>

            <ul class="space-y-2">
                <li
                    v-for="(m, i) in team"
                    :key="m.handle"
                    class="group relative"
                >
                    <button
                        :ref="(el) => el && (cards[i] = el as HTMLElement)"
                        type="button"
                        class="w-full rounded-lg border p-3 text-left transition-colors outline-none hover:bg-muted/60"
                        :style="
                            at === i
                                ? {
                                      borderColor: color(i),
                                      boxShadow: `0 0 0 1px ${color(i)}`,
                                  }
                                : {}
                        "
                        :aria-current="m.current ? 'true' : undefined"
                        @focus="at = i"
                        @mouseenter="at = i"
                        @click="pick(i)"
                    >
                        <span
                            class="flex items-center justify-between gap-3 text-sm"
                        >
                            <span class="flex min-w-0 items-center gap-2">
                                <span
                                    class="rounded px-1.5 py-0.5 text-xs font-semibold text-black"
                                    :style="{ backgroundColor: color(i) }"
                                    >{{
                                        m.role === 'lead' ? 'Lead' : m.handle
                                    }}</span
                                >
                                <kbd
                                    v-if="i < 9"
                                    class="rounded border px-1 font-mono text-[10px] text-muted-foreground"
                                    >{{ i + 1 }}</kbd
                                >
                                <span class="truncate font-semibold">{{
                                    m.name
                                }}</span>
                                <span
                                    v-if="m.current"
                                    class="text-xs text-muted-foreground"
                                    >open now</span
                                >
                            </span>
                            <span
                                class="shrink-0 text-xs"
                                :class="
                                    m.working
                                        ? 'text-foreground'
                                        : 'text-muted-foreground'
                                "
                                >{{ m.working ? 'Working…' : 'Idle' }}</span
                            >
                        </span>
                        <span
                            class="mt-1.5 block text-sm text-muted-foreground"
                        >
                            {{
                                m.lane ??
                                (m.role === 'lead'
                                    ? 'Talks with you, hands work to the member whose lane fits, and reports back.'
                                    : 'No lane yet, so the lead cannot hand it work. Give it one in Settings, Agent.')
                            }}
                        </span>
                        <span
                            v-if="m.status"
                            class="mt-1.5 flex items-center gap-1.5 text-xs"
                            data-testid="team-card-status"
                        >
                            <span
                                class="size-1.5 shrink-0 rounded-full"
                                :class="statusDot(m.status.state)"
                            />
                            <span class="min-w-0 truncate"
                                ><span class="font-medium">{{
                                    statusLabel(m.status.state)
                                }}</span
                                ><template v-if="m.status.text"
                                    >: {{ m.status.text }}</template
                                ></span
                            >
                            <span class="shrink-0 text-muted-foreground">{{
                                ago(m.status.at)
                            }}</span>
                        </span>
                        <span
                            class="mt-2 block rounded-md border bg-background/40 px-2.5 py-2"
                            data-testid="team-card-work"
                        >
                            <span
                                class="block text-[11px] font-medium tracking-wider text-muted-foreground uppercase"
                            >
                                {{
                                    m.role === 'lead'
                                        ? 'Conversations'
                                        : 'Pages'
                                }}
                                <span class="text-foreground">{{
                                    m.role === 'lead'
                                        ? m.conversations
                                        : m.pages
                                }}</span>
                            </span>
                            <span
                                v-if="!m.recent.length"
                                class="mt-1 block text-xs text-muted-foreground"
                                >Nothing here yet</span
                            >
                            <span
                                v-for="r in m.recent"
                                :key="r.label + (r.conversation ?? r.page)"
                                class="mt-1 block truncate text-xs"
                                >{{ plainTitle(r.label) }}</span
                            >
                        </span>
                        <span
                            class="mt-2 flex items-center justify-between gap-3 text-xs text-muted-foreground"
                        >
                            <span class="min-w-0 truncate">
                                {{ m.model ?? 'No model set'
                                }}<template v-if="m.crons !== null">
                                    · {{ m.crons }} cron{{
                                        m.crons === 1 ? '' : 's'
                                    }}
                                    on</template
                                ><template v-if="m.role !== 'lead'">
                                    · {{ m.conversations }} conversation{{
                                        m.conversations === 1 ? '' : 's'
                                    }}</template
                                >
                            </span>
                            <span
                                class="shrink-0"
                                :title="
                                    costTitle(
                                        m.tokens_today,
                                        m.unpriced_tokens_today,
                                    )
                                "
                                >{{
                                    costLabel(
                                        m.cost_today,
                                        m.unpriced_tokens_today,
                                    )
                                }}</span
                            >
                        </span>
                    </button>
                    <button
                        v-if="canManage && m.role !== 'lead'"
                        type="button"
                        class="absolute right-3 bottom-3 rounded-md p-1.5 text-muted-foreground opacity-0 transition group-hover:opacity-100 hover:bg-background hover:text-destructive focus-visible:opacity-100"
                        :aria-label="`Remove ${m.name}`"
                        :title="`Remove ${m.name}`"
                        @click="remove(m)"
                    >
                        <Trash2 class="size-4" />
                    </button>
                </li>
            </ul>

            <template v-if="canManage">
                <form
                    v-if="adding"
                    class="space-y-2 rounded-lg border border-dashed p-3 text-sm"
                    @submit.prevent="add"
                >
                    <label class="block"
                        >Role
                        <select
                            v-model="form.preset"
                            class="mt-1 w-full rounded-md border bg-background px-2 py-1"
                        >
                            <option value="">A blank member</option>
                            <option
                                v-for="p in presets"
                                :key="p.key"
                                :value="p.key"
                            >
                                {{ p.name }}
                            </option>
                        </select>
                    </label>
                    <label class="block"
                        >Name
                        <input
                            v-model="form.name"
                            maxlength="60"
                            :placeholder="
                                preset
                                    ? 'Leave empty to use the role\'s name'
                                    : 'Member name, such as API keeper'
                            "
                            class="mt-1 w-full rounded-md border bg-background px-2 py-1"
                        />
                    </label>
                    <label class="block"
                        >Lane (the kind of work this member owns)
                        <textarea
                            v-model="form.lane"
                            rows="2"
                            maxlength="500"
                            :placeholder="preset?.mission ?? ''"
                            class="mt-1 w-full rounded-md border bg-background px-2 py-1"
                        />
                    </label>
                    <div class="flex gap-2">
                        <Button type="submit" size="sm">Add member</Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            @click="adding = false"
                            >Cancel</Button
                        >
                    </div>
                </form>
                <Button
                    v-else-if="members < limit"
                    variant="outline"
                    size="sm"
                    class="justify-self-start"
                    @click="adding = true"
                    >Add a member</Button
                >
                <p v-else class="text-xs text-muted-foreground">
                    This team is full ({{ limit }} members).
                </p>
            </template>
            <p class="text-xs text-muted-foreground">
                The lead can also add members and hand them work when you ask it
                to.
            </p>
        </DialogContent>
    </Dialog>
</template>
