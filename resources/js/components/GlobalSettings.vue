<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { useEventListener } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import SettingsDialog from '@/components/factory/SettingsDialog.vue';
import { registerCommands } from '@/composables/useCommandPalette';
import { SETTINGS_KEYS } from '@/composables/useFactoryLayout';
import type { SettingsTab } from '@/composables/useFactoryLayout';
import { useSettingsDialog } from '@/composables/useSettingsDialog';
import type { Command } from '@/lib/palette';
import type { ActivityView, ApprovalView, CronView, SettingsPayload, SubagentDefaults, SubagentView, TraceTurn, UsageRow } from '@/types/factory';

type Bundle = { settings: SettingsPayload; team: { handle: string; name: string }[]; approvals: ApprovalView[]; activity: ActivityView[]; usage: Record<string, UsageRow[]>; traces: TraceTurn[]; cron: CronView[]; subagents: SubagentView[]; subagent_defaults: SubagentDefaults; theme: string; can_manage: boolean };

const { open, tab, currentFactory, lastFactory, openSettings } = useSettingsDialog();
const page = usePage();
const links = computed(() => (page.props.factoryLinks ?? []) as { uuid: string; name: string; project: string }[]);

// The factory the factory settings apply to: the open page's, else the one used last, else the first one the person can reach.
const factory = computed(() => {
    const reachable = (uuid: string | null) => links.value.find((f) => f.uuid === uuid);

    return reachable(currentFactory.value) ?? reachable(lastFactory.value) ?? links.value[0] ?? null;
});
const base = computed(() => (factory.value ? `/factories/${factory.value.uuid}` : null));

const bundle = ref<Bundle | null>(null);
const load = async () => {
    if (!base.value) return (bundle.value = null);
    const response = await fetch(`${base.value}/settings`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    bundle.value = response.ok ? await response.json() : null;
};
watch([open, base], ([isOpen]) => isOpen && load());

// The arrows in the popup step through the team. The server remembers the agent shown, so a save acts on it, and a
// factory page behind the popup switches to the same agent.
const switchAgent = async (handle: string) => {
    const from = base.value;
    if (!from) return;
    const response = await fetch(`${from}/settings?m=${encodeURIComponent(handle)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (!response.ok || base.value !== from) return;
    bundle.value = await response.json();
    if (currentFactory.value && currentFactory.value === factory.value?.uuid) router.get(from, { m: handle }, { preserveScroll: true });
};

// A factory page refetches its props whenever the factory reports activity. While the popup is open its lists follow:
// a scheduled job's last run, a new approval, the activity log. The settings being edited are left as they are, so a
// change that has not been saved is never overwritten.
const follow = async () => {
    const [from, editing] = [base.value, bundle.value];
    if (!open.value || !from || !editing) return;
    const response = await fetch(`${from}/settings`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (response.ok && open.value && base.value === from && bundle.value === editing) {
        bundle.value = { ...(await response.json()), settings: editing.settings };
    }
};
watch(() => page.props, follow);

const errors = computed(() => (page.props.errors ?? {}) as Record<string, string>);

const COMMANDS: [SettingsTab, string, string][] = [
    ['agent', 'Agent and prompts', 'S'], ['model', 'Model', 'M'], ['context', 'Context', 'C'], ['tools', 'Tools', 'T'],
    ['cron', 'Cron jobs', 'R'], ['subagents', 'Subagents', 'G'], ['approvals', 'Approvals', 'A'], ['activity', 'Activity log', 'O'], ['traces', 'Traces', 'E'], ['usage', 'Usage', 'U'], ['theme', 'Theme and appearance', 'H'], ['hotkeys', 'Hotkeys', '?'],
];
registerCommands(() => COMMANDS.map(([t, label, hint]): Command => ({ id: `settings:${t}`, group: 'Settings', label, hint, run: () => openSettings(t) })));

// Esc closes settings, including while a field inside has focus. Another dialog on top (a confirmation) gets Esc first.
useEventListener(
    window,
    'keydown',
    (e: KeyboardEvent) => {
        if (e.key !== 'Escape' || !open.value || e.defaultPrevented) return;
        if (document.querySelectorAll('[role="dialog"]').length > 1) return;
        e.preventDefault();
        open.value = false;
    },
    { capture: true },
);

// Cmd+, opens settings from anywhere, including while typing. The letter keys work when no field has focus.
useEventListener(window, 'keydown', (e: KeyboardEvent) => {
    if ((e.metaKey || e.ctrlKey) && e.key === ',') {
        e.preventDefault();
        return openSettings();
    }

    const el = e.target as HTMLElement;
    if (['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName) || e.metaKey || e.ctrlKey || e.altKey || el.isContentEditable) return;

    const to = SETTINGS_KEYS[e.key.toLowerCase()];
    if (to && (!e.shiftKey || e.key === '?')) {
        e.preventDefault();
        openSettings(to);
    } else if (e.key === ',') {
        e.preventDefault();
        openSettings();
    }
});
</script>

<template>
    <SettingsDialog
        v-model:open="open"
        v-model:tab="tab"
        :base="base"
        :factory-name="factory?.name ?? null"
        :can-manage="bundle?.can_manage ?? false"
        :settings="bundle?.settings"
        :team="bundle?.team"
        :approvals="bundle?.approvals"
        :activity="bundle?.activity"
        :usage="bundle?.usage"
        :traces="bundle?.traces"
        :cron="bundle?.cron"
        :subagents="bundle?.subagents"
        :subagent-defaults="bundle?.subagent_defaults"
        :theme="bundle?.theme ?? 'default'"
        :errors="errors"
        @refresh="load"
        @agent="switchAgent"
    />
</template>
