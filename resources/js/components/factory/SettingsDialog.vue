<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { useEventListener } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import AppearanceTabs from '@/components/AppearanceTabs.vue';
import ModelLoadBar from '@/components/factory/ModelLoadBar.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { confirmAction } from '@/composables/useConfirm';
import { useModelLoad } from '@/composables/useModelLoad';
import type { SettingsTab } from '@/composables/useFactoryLayout';
import { describeCron } from '@/lib/cron';
import { ago } from '@/lib/time';
import type { ActivityView, ApprovalView, CronView, SettingsPayload, SubagentDefaults, SubagentView, TraceTurn, UsageRow } from '@/types/factory';

const open = defineModel<boolean>('open', { required: true });
const tab = defineModel<SettingsTab>('tab', { required: true });

const props = defineProps<{
    base: string | null;
    factoryName: string | null;
    canManage: boolean;
    settings?: SettingsPayload;
    team?: { handle: string; name: string }[];
    theme: string;
    approvals?: ApprovalView[];
    activity?: ActivityView[];
    usage?: Record<string, UsageRow[]>;
    traces?: TraceTurn[];
    cron?: CronView[];
    subagents?: SubagentView[];
    subagentDefaults?: SubagentDefaults;
    errors: Record<string, string>;
}>();
const emit = defineEmits<{ refresh: []; agent: [handle: string] }>();
const HOTKEYS = computed(() => (usePage().props.hotkeys ?? []) as [string, string][]);

// The popup is one agent's setup. The arrows step to the agent before or after it on the team, and wrap at the ends.
const step = (by: number) => {
    const team = props.team ?? [];
    const at = team.findIndex((m) => m.handle === props.settings?.agent?.handle);
    if (team.length > 1 && at !== -1) emit('agent', team[(at + by + team.length) % team.length].handle);
};
useEventListener(window, 'keydown', (e: KeyboardEvent) => {
    const el = e.target as HTMLElement;
    if (!open.value || !['ArrowLeft', 'ArrowRight'].includes(e.key) || e.metaKey || e.ctrlKey || e.altKey || e.shiftKey) return;
    if (['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName) || el.isContentEditable || document.querySelectorAll('[role="dialog"]').length > 1) return;
    e.preventDefault();
    step(e.key === 'ArrowLeft' ? -1 : 1);
});


const usageDays = ref('7');
const usageRows = computed(() => props.usage?.[usageDays.value] ?? []);

const traceSearch = ref('');
const traceFilter = ref<'all' | 'tools' | 'errors' | 'subagent'>('all');
const traceWithin = ref(0);
const visibleTraces = computed(() => {
    const q = traceSearch.value.trim().toLowerCase();
    const since = traceWithin.value ? Date.now() - traceWithin.value * 60_000 : 0;

    return (props.traces ?? []).filter((turn) => {
        if (since && new Date(turn.at).getTime() < since) return false;
        if (traceFilter.value === 'tools' && !turn.tools.length) return false;
        if (traceFilter.value === 'errors' && !turn.tools.some((t) => t.status !== 'completed' || t.error)) return false;
        if (traceFilter.value === 'subagent' && !turn.tools.some((t) => t.subagent)) return false;
        if (!q) return true;

        return [turn.conversation, turn.provider, turn.model, ...turn.tools.flatMap((t) => [t.tool, t.status, t.error ?? ''])].some((s) => s.toLowerCase().includes(q));
    });
});

const sections: { group: string; items: [SettingsTab, string, string][] }[] = [
    { group: 'Essentials', items: [['agent', 'Agent', 'S']] },
    { group: 'Core', items: [['model', 'Model', 'M'], ['context', 'Context', 'C'], ['tools', 'Tools', 'T']] },
    { group: 'Advanced', items: [['cron', 'Cron', 'R'], ['subagents', 'Subagents', 'G'], ['approvals', 'Approvals', 'A'], ['activity', 'Activity', 'O'], ['traces', 'Traces', 'E'], ['usage', 'Usage', 'U'], ['theme', 'Theme', 'H'], ['hotkeys', 'Hotkeys', '?']] },
];

const FACTORY_TABS: SettingsTab[] = ['agent', 'model', 'context', 'tools', 'cron', 'subagents', 'approvals', 'activity', 'traces', 'usage'];
// Without a factory only the personal tabs make sense.
const visibleSections = computed(() => sections.map((g) => ({ ...g, items: g.items.filter(([id]) => props.base || !FACTORY_TABS.includes(id)) })).filter((g) => g.items.length));
watch(() => props.base, (b) => !b && FACTORY_TABS.includes(tab.value) && (tab.value = 'theme'));

const form = ref({ name: '', lane: '', runtime: 'laravel-ai', instructions: '', provider: '', model: '', reasoning: '', window: 8192, compact: 70, force: 90, bar: 'inline' });
const cronForm = ref({ name: '', schedule: '*/15 * * * *', prompt: '' });
const toolSearch = ref('');
type ModelOption = { id: string; tools: boolean | null; vision?: boolean | null; loaded?: boolean | null; context?: number | null };
type ProviderList = { name: string; local: boolean; configured: boolean; models: ModelOption[] };
const providers = ref<ProviderList[]>([]);
const loadingModels = ref(false);
const modelFilter = ref('');

watch(
    () => props.settings?.agent,
    (a) => {
        if (!a) return;
        form.value = {
            name: a.name, lane: a.lane ?? '', runtime: a.runtime, instructions: a.instructions ?? '', provider: a.provider ?? '', model: a.model ?? '', reasoning: a.reasoning ?? '',
            window: a.context.window, compact: a.context.compact_at_pct, force: a.context.force_at_pct, bar: a.context.bar,
        };
    },
    { immediate: true },
);

async function loadModels(refresh = false) {
    if (!props.base) return;
    loadingModels.value = true;
    try {
        const res = await fetch(`${props.base}/models${refresh ? '?refresh=1' : ''}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (res.ok) providers.value = (await res.json()).providers;
    } finally {
        loadingModels.value = false;
    }
}

type RuntimeStatus = { runtime: string; signed_in: boolean; command: string; models: { id: string; label: string }[] };
const runtimeStatus = ref<RuntimeStatus | null>(null);
const checkingRuntime = ref(false);

async function checkRuntime(refresh = false) {
    if (!props.base || form.value.runtime === 'laravel-ai') return;
    const asked = form.value.runtime;
    checkingRuntime.value = true;
    try {
        const res = await fetch(`${props.base}/runtime-status?runtime=${asked}${refresh ? '&refresh=1' : ''}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        // The person may have picked another runtime while this was running. Keep only the answer that is still asked for.
        if (res.ok && form.value.runtime === asked) {
            runtimeStatus.value = await res.json();
            // A model saved for another runtime is not one of this CLI's, so it falls back to the CLI's default instead of being sent to it.
            const models = runtimeStatus.value?.models ?? [];
            if (models.length && form.value.model && !models.some((m) => m.id === form.value.model)) form.value.model = '';
        }
    } finally {
        checkingRuntime.value = false;
    }
}

watch(
    () => [open.value, tab.value, form.value.runtime],
    () => {
        runtimeStatus.value = null;
        if (open.value && tab.value === 'model') void checkRuntime();
    },
);

watch(
    () => [open.value, tab.value],
    () => {
        if (open.value && tab.value === 'model' && !providers.value.length) void loadModels();
    },
);

const configuredProviders = computed(() => providers.value.filter((p) => p.configured));
const activeProvider = computed(() => form.value.provider || props.settings?.agent?.defaults.provider || '');
const modelOptions = computed<ModelOption[]>(() => {
    const listed = providers.value.find((p) => p.name === activeProvider.value)?.models ?? [];
    // A model saved earlier that the provider no longer lists must stay selectable, not silently disappear.
    return form.value.model && !listed.some((m) => m.id === form.value.model) ? [{ id: form.value.model, tools: null }, ...listed] : listed;
});
const visibleModels = computed(() => modelOptions.value.filter((m) => m.id === form.value.model || m.id.toLowerCase().includes(modelFilter.value.toLowerCase())));
const selectedModel = computed(() => modelOptions.value.find((m) => m.id === form.value.model));
const defaultNoTools = computed(() => {
    const model = props.settings?.agent?.defaults.model;
    return !!model && providers.value.find((p) => p.name === activeProvider.value)?.models.find((m) => m.id === model)?.tools === false;
});
// --- loading a local model with progress ---------------------------------------------------------------------------
const polling = ref(false);
// The model that would be used: the one chosen, or the factory default when Provider and Model are both left on Default.
const effectiveModel = computed(() => form.value.model || (!form.value.provider ? props.settings?.agent?.defaults.model ?? '' : ''));
const picked = computed(() => (effectiveModel.value ? { provider: activeProvider.value, model: effectiveModel.value } : null));
const { load: pickedLoad, offset: pickedOffset } = useModelLoad(() => props.base ?? '', () => polling.value, () => picked.value);
const activeEntry = computed(() => providers.value.find((p) => p.name === activeProvider.value));
// Only for a local provider, only for an owner, and only for a model that is not already known to be loaded.
const canLoad = computed(() => !!props.base && props.canManage && !!effectiveModel.value && !!activeEntry.value?.local && activeEntry.value.models.find((m) => m.id === effectiveModel.value)?.loaded !== true);

const xsrf = () => decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='))?.split('=')[1] ?? '');
const startLoad = async () => {
    if (!picked.value || !props.base) return;
    const response = await fetch(`${props.base}/model-load`, {
        method: 'POST',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf() },
        credentials: 'same-origin',
        body: JSON.stringify(picked.value),
    });
    if (response.ok) polling.value = true;
    else toast.error((await response.json().catch(() => ({}))).message ?? 'That model could not be loaded.');
};
// When the load ends, stop following it and refresh the list so "loaded" shows.
watch(pickedLoad, (state) => {
    if (!polling.value || !state || state.status === 'loading') return;
    polling.value = false;
    if (state.status === 'loaded') {
        toast.success(`${state.model} is loaded.`);
        void loadModels(true);
    }
});

const toolView = ref<'title' | 'description' | 'params'>('title');
const toolViews = [['title', 'Title only'], ['description', 'Description'], ['params', 'Params']] as const;
const toolGroups = computed(() => {
    const q = toolSearch.value.trim().toLowerCase();
    const groups = new Map<string, NonNullable<typeof props.settings>['tools']>();
    for (const t of props.settings?.tools ?? []) {
        if (q && ![t.name, t.description ?? '', t.group].some((v) => v.toLowerCase().includes(q))) continue;
        groups.set(t.group, [...(groups.get(t.group) ?? []), t]);
    }

    return [...groups].map(([group, tools]) => ({ group, tools, on: tools.filter((t) => t.enabled).length }));
});
const options = { preserveScroll: true, preserveState: true, onSuccess: () => emit('refresh') };
// Same, and it says so: a saved change shows a message, and a refused one shows why.
const saved = (message: string) => ({
    ...options,
    onSuccess: () => {
        emit('refresh');
        toast.success(message);
    },
    onError: (errors: Record<string, string>) => toast.error(String(Object.values(errors)[0] ?? 'That could not be saved.')),
});

const saveAgent = (data: Parameters<typeof router.patch>[1], message = 'Saved. It applies from the next message.') => router.patch(`${props.base}/agent`, data, saved(message));
const saveTools = (tools: { id: number; enabled: boolean }[]) => router.put(`${props.base}/agent/tools`, { tools }, saved('Tools updated.'));
const toggleTool = (id: number, enabled: boolean) =>
    saveTools((props.settings?.tools ?? []).map((t) => ({ id: t.id, enabled: t.id === id ? enabled : t.enabled })));

const addCron = () => router.post(`${props.base}/cron`, cronForm.value, { ...options, onSuccess: () => { cronForm.value.name = ''; cronForm.value.prompt = ''; emit('refresh'); } });
const toggleCron = (job: CronView) => router.patch(`${props.base}/cron/${job.id}`, { enabled: !job.enabled }, options);
const runCron = (job: CronView) => router.post(`${props.base}/cron/${job.id}/run`, {}, options);
const removeCron = async (job: CronView) => {
    const ok = await confirmAction({ title: `Delete "${job.name}"?`, description: 'The scheduled job stops running. This cannot be undone.', confirmLabel: 'Delete', destructive: true });
    if (ok) router.delete(`${props.base}/cron/${job.id}`, options);
};
const cancelSubagent = (run: SubagentView) => router.post(`${props.base}/subagents/${run.id}/cancel`, {}, options);
const active = (run: SubagentView) => ['pending', 'running'].includes(run.status);
const decide = (approval: ApprovalView, decision: 'approve' | 'deny') => router.post(`${props.base}/approvals/${approval.id}/decide`, { decision }, options);

const at = (v: string | null) => (v ? new Date(v).toLocaleString() : 'never');
// Schedules are in UTC, so a job's last run is shown in UTC too, with how long ago it was.
const atUtc = (v: string | null) => (v ? `${new Date(v).toISOString().slice(0, 16).replace('T', ' ')} UTC (${ago(v) === 'now' ? 'just now' : `${ago(v)} ago`})` : 'never');
const err = (key: string) => props.errors[key];
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[85vh] w-[min(56rem,95vw)] max-w-none overflow-hidden p-0 sm:max-w-none" @close-auto-focus.prevent>
            <DialogHeader class="flex-row items-center gap-3 border-b px-6 py-4">
                <DialogTitle>{{ factoryName ? `Settings · ${factoryName}` : 'Settings' }}<span v-if="settings?.agent" class="font-normal text-muted-foreground"> · {{ settings.agent.name }} ({{ settings.agent.role === 'lead' ? 'lead' : settings.agent.handle }})</span></DialogTitle>
                <div v-if="settings?.agent && (team ?? []).length > 1" class="flex items-center gap-1">
                    <Button size="icon" variant="ghost" class="size-7" aria-label="Previous agent" title="Previous agent (←)" @click="step(-1)"><ChevronLeft class="size-4" /></Button>
                    <Button size="icon" variant="ghost" class="size-7" aria-label="Next agent" title="Next agent (→)" @click="step(1)"><ChevronRight class="size-4" /></Button>
                </div>
            </DialogHeader>

            <div class="grid min-h-[28rem] grid-cols-[11rem_minmax(0,1fr)]">
                <nav class="max-h-[calc(85vh-5rem)] overflow-y-auto border-r py-2" aria-label="Settings sections">
                    <template v-for="g in visibleSections" :key="g.group">
                        <p class="px-5 pb-1 pt-3 text-[11px] font-medium uppercase tracking-wider text-muted-foreground">{{ g.group }}</p>
                        <button
                            v-for="[id, label, key] in g.items"
                            :key="id"
                            class="flex w-full items-center justify-between px-5 py-2 text-left text-sm hover:bg-muted"
                            :class="{ 'bg-muted font-medium': tab === id }"
                            @click="tab = id"
                        >
                            {{ label }}
                            <kbd class="rounded border px-1 font-mono text-[10px] text-muted-foreground">{{ key }}</kbd>
                        </button>
                    </template>
                </nav>

                <div class="max-h-[calc(85vh-5rem)] overflow-y-auto p-6 text-sm">
                    <p v-if="!canManage && ['agent', 'model', 'context', 'tools', 'cron', 'subagents'].includes(tab)" class="mb-4 rounded-md border p-3 text-muted-foreground">
                        Only a project owner can change these settings.
                    </p>
                    <p v-if="Object.keys(errors).length" class="mb-4 text-destructive">{{ Object.values(errors)[0] }}</p>

                    <!-- Agent: name and prompts -->
                    <form v-if="tab === 'agent'" class="space-y-3" @submit.prevent="saveAgent({ name: form.name, lane: form.lane || null, instructions: form.instructions })">
                        <label class="block">Name<input v-model="form.name" class="mt-1 w-full rounded-md border bg-background px-2 py-1" /></label>
                        <label class="block">Lane (the kind of work this agent owns. The lead reads it to decide who gets what)
                            <textarea v-model="form.lane" rows="2" maxlength="500" class="mt-1 w-full rounded-md border bg-background px-2 py-1" />
                        </label>
                        <label class="block">System prompt (the agent's mission, instructions and boundaries)
                            <textarea v-model="form.instructions" rows="14" class="mt-1 w-full rounded-md border bg-background px-2 py-1" />
                        </label>
                        <Button type="submit" :disabled="!canManage">Save</Button>
                    </form>

                    <!-- Model -->
                    <form v-else-if="tab === 'model'" class="space-y-3" @submit.prevent="saveAgent({ runtime: form.runtime, provider: form.provider || null, model: form.model || null, reasoning: form.reasoning || null })">
                        <label class="block">Runtime
                            <select v-model="form.runtime" class="mt-1 w-full rounded-md border bg-background px-2 py-1" @change="form.model = ''">
                                <option value="laravel-ai">Factory agent (API keys and local models)</option>
                                <option value="codex-cli">Codex CLI (signed-in ChatGPT account)</option>
                                <option value="claude-cli">Claude CLI (signed-in Claude account)</option>
                            </select>
                        </label>

                        <template v-if="form.runtime === 'laravel-ai'">
                            <p class="text-muted-foreground">
                                Leave a choice on Default to use the factory default ({{ settings?.agent?.defaults.provider }} {{ settings?.agent?.defaults.model }}).
                                Hosted Ollama models (names with "cloud") are not listed.
                            </p>
                            <p v-if="selectedModel?.tools === false || (!form.model && defaultNoTools)" class="rounded-md border border-amber-500/50 p-3 text-amber-700 dark:text-amber-400">
                                This model cannot call tools. The agent will answer without its tools.
                            </p>

                            <label class="block">Provider
                                <select v-model="form.provider" class="mt-1 w-full rounded-md border bg-background px-2 py-1" @change="form.model = ''">
                                    <option value="">Default ({{ settings?.agent?.defaults.provider }})</option>
                                    <option v-for="p in configuredProviders" :key="p.name" :value="p.name">{{ p.name }}{{ p.local ? ' (local)' : '' }}</option>
                                </select>
                            </label>

                            <div class="block">
                                <div class="flex items-center justify-between">
                                    <label for="factory-model">Model</label>
                                    <button type="button" class="text-xs underline" :disabled="loadingModels" @click="loadModels(true)">{{ loadingModels ? 'Loading…' : 'Reload list' }}</button>
                                </div>
                                <input v-if="modelOptions.length > 12" v-model="modelFilter" class="mt-1 w-full rounded-md border bg-background px-2 py-1" placeholder="Filter models" aria-label="Filter models" />
                                <select id="factory-model" v-model="form.model" class="mt-1 w-full rounded-md border bg-background px-2 py-1">
                                    <option value="">Default{{ settings?.agent?.defaults.model && !form.provider ? ` (${settings.agent.defaults.model})` : '' }}</option>
                                    <option v-for="m in visibleModels" :key="m.id" :value="m.id">{{ m.id }}{{ m.vision ? ' · vision' : '' }}{{ m.tools === false ? ' · no tools' : '' }}{{ m.loaded ? ' · loaded' : '' }}</option>
                                </select>
                                <div v-if="polling && pickedLoad" class="mt-2"><ModelLoadBar :load="pickedLoad" :offset="pickedOffset" /></div>
                                <div v-else-if="canLoad" class="mt-2 flex items-center gap-2 text-xs text-muted-foreground">
                                    <Button type="button" size="sm" variant="outline" @click="startLoad">Load now</Button>
                                    <span class="text-muted-foreground">Loads it into memory now, so the first message does not wait.</span>
                                </div>
                                <p v-if="!loadingModels && !modelOptions.length" class="mt-1 text-xs text-muted-foreground">
                                    No models were listed for this provider. Check that it is running or that its key is set, then reload.
                                </p>
                            </div>

                        </template>
                        <template v-else>
                            <p class="rounded-md border border-amber-500/50 p-3 text-amber-700 dark:text-amber-400">
                                This runs the vendor's own CLI as the server user, read-only on a copy of the project. The factory's tools, subagents and tool chips are not available, and usage is not metered here.
                            </p>
                            <div v-if="checkingRuntime && !runtimeStatus" class="text-xs text-muted-foreground">Checking sign-in…</div>
                            <div v-else-if="runtimeStatus?.signed_in" class="rounded-md border p-3 text-xs">
                                Signed in on the server. <button type="button" class="underline" :disabled="checkingRuntime" @click="checkRuntime(true)">{{ checkingRuntime ? 'Checking…' : 'Check again' }}</button>
                            </div>
                            <div v-else-if="runtimeStatus" :aria-busy="checkingRuntime" :class="checkingRuntime && 'opacity-60'" class="space-y-2 rounded-md border border-red-500/50 p-3 text-xs text-red-700 dark:text-red-400">
                                <p class="font-medium">Not signed in, or the CLI was not found on the server.</p>
                                <ol class="list-decimal space-y-1 pl-4">
                                    <li>Open a terminal on the machine that runs the queue worker, as the same user that runs it.</li>
                                    <li>Run <code class="rounded bg-muted px-1 py-0.5">{{ runtimeStatus.command }}</code> and finish the sign-in in the browser.</li>
                                    <li>Come back here and <button type="button" class="underline" :disabled="checkingRuntime" @click="checkRuntime(true)">{{ checkingRuntime ? 'checking…' : 'check again' }}</button>. No restart is needed.</li>
                                </ol>
                                <p class="text-muted-foreground">If the command is not found, install the CLI first, or set its full path in FACTORY_CODEX_BINARY or FACTORY_CLAUDE_BINARY.</p>
                            </div>
                            <label v-if="runtimeStatus?.models.length" class="block">Model
                                <select v-model="form.model" class="mt-1 w-full rounded-md border bg-background px-2 py-1">
                                    <option value="">Default (the CLI's own)</option>
                                    <option v-for="m in runtimeStatus.models" :key="m.id" :value="m.id">{{ m.label }}{{ m.label === m.id ? '' : ` (${m.id})` }}</option>
                                </select>
                            </label>
                            <label v-else class="block">Model
                                <input v-model="form.model" class="mt-1 w-full rounded-md border bg-background px-2 py-1" placeholder="Leave empty for the CLI's own default" />
                                <span class="mt-1 block text-xs text-muted-foreground">The CLI did not list its models, so type one or leave this empty.</span>
                            </label>
                        </template>

                        <label v-if="form.runtime === 'laravel-ai'" class="block">Reasoning
                            <select v-model="form.reasoning" class="mt-1 w-full rounded-md border bg-background px-2 py-1">
                                <option value="">Default</option><option value="low">Low</option><option value="medium">Medium</option><option value="high">High</option>
                            </select>
                        </label>
                        <Button type="submit" :disabled="!canManage">Save</Button>
                    </form>

                    <!-- Context -->
                    <form v-else-if="tab === 'context'" class="space-y-3" @submit.prevent="saveAgent({ context: { window: Number(form.window), compact_at_pct: Number(form.compact), force_at_pct: Number(form.force), bar: form.bar } })">
                        <p class="text-muted-foreground">The bar estimates how full the context window is. Automatic compaction is not active yet, so the markers show where it will act.</p>
                        <label class="block">Context window (tokens)<input v-model="form.window" type="number" min="1024" class="mt-1 w-full rounded-md border bg-background px-2 py-1" /></label>
                        <label class="block">Start a summary at (% full)<input v-model="form.compact" type="number" min="10" max="95" class="mt-1 w-full rounded-md border bg-background px-2 py-1" /></label>
                        <label class="block">Force a summary at (% full)<input v-model="form.force" type="number" min="20" max="99" class="mt-1 w-full rounded-md border bg-background px-2 py-1" /></label>
                        <label class="block">Show the bar
                            <select v-model="form.bar" class="mt-1 w-full rounded-md border bg-background px-2 py-1"><option value="inline">Inline</option><option value="full">Full width</option><option value="hidden">Hidden</option></select>
                        </label>
                        <p v-if="err('context.force_at_pct')" class="text-destructive">{{ err('context.force_at_pct') }}</p>
                        <Button type="submit" :disabled="!canManage">Save</Button>
                    </form>

                    <!-- Tools -->
                    <div v-else-if="tab === 'tools'" class="space-y-3">
                        <p v-if="settings?.agent && !settings.agent.tools_supported" class="rounded-md border border-amber-500/50 p-3 text-amber-700 dark:text-amber-400">
                            The current model cannot call tools, so the agent answers without them. Pick a model that supports tools in the Model tab.
                        </p>
                        <p class="text-muted-foreground">Every tool the agent can call, grouped by what it works on. Turn any tool off with one click. It applies from the agent's next request, and the server blocks a disabled tool.</p>
                        <div class="flex items-center gap-2">
                            <input v-model="toolSearch" type="search" placeholder="Search tools" class="min-w-0 flex-1 rounded-md border bg-background px-2 py-1" aria-label="Search tools" />
                            <div class="flex shrink-0 overflow-hidden rounded-md border" role="group" aria-label="How much to show">
                                <button v-for="[v, label] in toolViews" :key="v" type="button" :aria-pressed="toolView === v" class="px-2.5 py-1 text-xs not-first:border-l" :class="toolView === v ? 'bg-muted text-foreground' : 'text-muted-foreground'" @click="toolView = v">{{ label }}</button>
                            </div>
                        </div>
                        <p v-if="!settings?.tools.length" class="text-muted-foreground">No tools are registered.</p>
                        <p v-else-if="!toolGroups.length" class="text-muted-foreground">No tools match "{{ toolSearch }}".</p>
                        <section v-for="g in toolGroups" :key="g.group">
                            <h3 class="mb-2 mt-4 text-[11px] font-medium uppercase tracking-wider text-muted-foreground">{{ g.group }} <span class="ml-1 normal-case tracking-normal">{{ g.on }}/{{ g.tools.length }} on</span></h3>
                            <div class="grid gap-2" :class="toolView === 'title' ? 'grid-cols-[repeat(auto-fill,minmax(190px,1fr))]' : 'grid-cols-[repeat(auto-fill,minmax(290px,1fr))]'">
                                <div v-for="t in g.tools" :key="t.id" class="flex flex-col gap-1 rounded-md border p-2" :class="{ 'opacity-60': !t.enabled }">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="truncate font-mono text-xs text-primary">{{ t.name }}</span>
                                        <button type="button" role="switch" :aria-checked="t.enabled" :aria-label="`${t.name} enabled`" :disabled="!canManage" class="relative h-5 w-[34px] shrink-0 rounded-full transition-colors disabled:cursor-not-allowed" :class="t.enabled ? 'bg-primary' : 'bg-muted'" @click="toggleTool(t.id, !t.enabled)">
                                            <span class="absolute left-0.5 top-0.5 size-4 rounded-full bg-background transition-transform" :class="t.enabled ? 'translate-x-3.5' : ''" />
                                        </button>
                                    </div>
                                    <p v-if="toolView === 'description'" class="text-xs text-muted-foreground">{{ t.description }}<span v-if="!t.approved"> · not approved</span></p>
                                    <div v-if="toolView === 'params'" class="font-mono text-[11px]">
                                        <span v-if="!t.params.length" class="text-muted-foreground">no arguments</span>
                                        <div v-for="p in t.params" :key="p.name">{{ p.name }}{{ p.required ? '' : '?' }}: <span class="text-muted-foreground">{{ p.type }}</span></div>
                                    </div>
                                </div>
                            </div>
                        </section>
                    </div>

                    <!-- Cron -->
                    <div v-else-if="tab === 'cron'" class="space-y-4">
                        <p class="text-muted-foreground">Scheduled prompts become work items on a schedule (UTC). The scheduler must be running (<code>just schedule</code>).</p>
                        <article v-for="job in cron ?? []" :key="job.id" class="rounded-md border p-3">
                            <div class="flex items-center justify-between gap-2">
                                <div>
                                    <span class="font-medium">{{ job.name }} <code class="text-xs text-muted-foreground">{{ job.schedule }}</code></span>
                                    <p v-if="describeCron(job.schedule)" class="text-xs text-muted-foreground">{{ describeCron(job.schedule) }}</p>
                                </div>
                                <span class="flex items-center gap-2">
                                    <label class="flex items-center gap-1 text-xs"><input type="checkbox" :checked="job.enabled" :disabled="!canManage" @change="toggleCron(job)" /> on</label>
                                    <Button size="sm" variant="outline" @click="runCron(job)">Run now</Button>
                                    <Button size="sm" variant="ghost" :disabled="!canManage" @click="removeCron(job)">Delete</Button>
                                </span>
                            </div>
                            <p class="mt-1 text-muted-foreground">{{ job.prompt }}</p>
                            <p class="mt-1 text-xs text-muted-foreground">Last run: {{ atUtc(job.last_run_at) }}</p>
                        </article>
                        <p v-if="!(cron ?? []).length" class="text-muted-foreground">No scheduled jobs.</p>
                        <form class="space-y-2 border-t pt-4" @submit.prevent="addCron">
                            <h3 class="font-medium">New scheduled job</h3>
                            <input v-model="cronForm.name" placeholder="Name" class="w-full rounded-md border bg-background px-2 py-1" required />
                            <input v-model="cronForm.schedule" placeholder="Cron expression" class="w-full rounded-md border bg-background px-2 py-1 font-mono" required />
                            <p class="text-xs text-muted-foreground">{{ describeCron(cronForm.schedule) ?? 'A cron expression: minute, hour, day of the month, month, day of the week.' }}</p>
                            <textarea v-model="cronForm.prompt" rows="3" placeholder="Prompt" class="w-full rounded-md border bg-background px-2 py-1" required />
                            <p v-if="err('schedule')" class="text-destructive">{{ err('schedule') }}</p>
                            <Button type="submit" :disabled="!canManage">Add</Button>
                        </form>
                    </div>

                    <!-- Subagents -->
                    <div v-else-if="tab === 'subagents'" class="space-y-3">
                        <p class="text-muted-foreground">
                            One-off agents the main agent starts for a single task. Each runs with only the tools it was handed. The tool call limit and time limit are checked at every tool call, and a job that overruns its time is cut off shortly after:
                            {{ subagentDefaults?.max_tool_calls ?? '?' }} tool calls, {{ subagentDefaults?.timeout_seconds ?? '?' }} seconds, {{ subagentDefaults?.max_concurrent ?? '?' }} at a time.
                            The limits are set on the server.
                        </p>
                        <p v-if="!(subagents ?? []).length" class="text-muted-foreground">No subagent runs yet.</p>
                        <article v-for="run in subagents ?? []" :key="run.id" class="rounded-md border p-3">
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-medium">Run {{ run.id }} <span class="text-xs text-muted-foreground">by {{ run.spawned_by }}</span></span>
                                <span class="flex items-center gap-2">
                                    <Badge variant="secondary">{{ run.status }}{{ run.limit ? ` (${run.limit} limit)` : '' }}</Badge>
                                    <Button v-if="active(run)" size="sm" variant="outline" :disabled="!canManage" @click="cancelSubagent(run)">Cancel</Button>
                                </span>
                            </div>
                            <p class="mt-1 whitespace-pre-wrap">{{ run.prompt }}</p>
                            <p class="mt-1 text-xs text-muted-foreground">Tools: {{ run.tools.length ? run.tools.join(', ') : 'none' }} · {{ run.calls }} of {{ run.max_tool_calls }} calls · started {{ at(run.started_at) }}</p>
                            <details v-if="run.tool_calls?.length" class="mt-2">
                                <summary class="cursor-pointer text-xs text-muted-foreground">Tool calls</summary>
                                <div v-for="(call, i) in run.tool_calls" :key="i" class="mt-1 border-t pt-1 text-xs">
                                    <span class="font-medium">{{ call.tool }}</span> · {{ call.status }} · {{ call.duration_ms }} ms
                                    <pre v-if="call.input" class="whitespace-pre-wrap">{{ JSON.stringify(call.input, null, 2) }}</pre>
                                    <pre v-if="call.output" class="whitespace-pre-wrap">{{ JSON.stringify(call.output, null, 2) }}</pre>
                                    <p v-if="call.error" class="text-destructive">{{ call.error }}</p>
                                </div>
                            </details>
                            <p v-if="run.partial" class="mt-2 text-xs text-muted-foreground">Stopped early. This result is partial.</p>
                            <pre v-if="run.output" class="mt-2 text-xs whitespace-pre-wrap">{{ run.output }}</pre>
                            <p v-if="run.error" class="mt-2 text-destructive">{{ run.error }}</p>
                        </article>
                        <p v-if="err('subagent')" class="text-destructive">{{ err('subagent') }}</p>
                    </div>

                    <!-- Approvals -->
                    <div v-else-if="tab === 'approvals'" class="space-y-3">
                        <p v-if="!(approvals ?? []).length" class="text-muted-foreground">No approval requests. Requests appear when a workflow step needs a human decision.</p>
                        <article v-for="a in approvals ?? []" :key="a.id" class="rounded-md border p-3">
                            <div class="flex items-center justify-between"><span class="font-medium">{{ a.summary ?? a.work_item }}</span><Badge variant="secondary">{{ a.status }}</Badge></div>
                            <pre v-if="a.action" class="mt-2 text-xs whitespace-pre-wrap">{{ JSON.stringify(a.action, null, 2) }}</pre>
                            <div v-if="a.status === 'pending'" class="mt-2 flex gap-2">
                                <Button size="sm" @click="decide(a, 'approve')">Approve</Button>
                                <Button size="sm" variant="outline" @click="decide(a, 'deny')">Deny</Button>
                            </div>
                        </article>
                    </div>

                    <!-- Activity -->
                    <div v-else-if="tab === 'activity'" class="space-y-1">
                        <p v-if="!(activity ?? []).length" class="text-muted-foreground">Nothing has happened yet.</p>
                        <div v-for="e in activity ?? []" :key="e.id" class="border-b py-2">
                            <div>{{ e.summary }}</div>
                            <div class="text-xs text-muted-foreground">{{ e.actor }} · {{ e.kind }} · {{ at(e.at) }}</div>
                        </div>
                    </div>

                    <div v-else-if="tab === 'traces'" class="space-y-3">
                        <p class="text-muted-foreground">The agent's recent turns, newest first: the model that answered, its tokens, and each tool it called.</p>
                        <div class="flex items-center gap-2">
                            <input v-model="traceSearch" type="search" aria-label="Search traces" placeholder="Search conversation, model, tool or error" class="min-w-0 flex-1 rounded-md border bg-background px-2 py-1 text-xs" />
                            <select v-model="traceFilter" aria-label="Filter traces" class="rounded-md border bg-background px-1.5 py-1 text-xs">
                                <option value="all">All turns</option>
                                <option value="tools">Used tools</option>
                                <option value="errors">Tool errors</option>
                                <option value="subagent">Subagent calls</option>
                            </select>
                            <select v-model.number="traceWithin" aria-label="Within the last" class="rounded-md border bg-background px-1.5 py-1 text-xs">
                                <option :value="0">Any time</option>
                                <option :value="15">Last 15 min</option>
                                <option :value="60">Last hour</option>
                                <option :value="1440">Last 24 hours</option>
                                <option :value="10080">Last 7 days</option>
                            </select>
                        </div>
                        <p v-if="!(traces ?? []).length" class="text-muted-foreground">No replies yet.</p>
                        <p v-else-if="!visibleTraces.length" class="text-muted-foreground">No turns match.</p>
                        <div v-for="turn in visibleTraces" :key="turn.id" class="rounded-md border p-3">
                            <div class="flex items-baseline justify-between gap-2">
                                <span class="truncate font-medium">{{ turn.conversation }}</span>
                                <span class="shrink-0 text-xs text-muted-foreground">{{ at(turn.at) }}</span>
                            </div>
                            <div class="text-xs text-muted-foreground">{{ turn.provider }} · {{ turn.model }} · {{ turn.input.toLocaleString() }} in · {{ turn.output.toLocaleString() }} out</div>
                            <ul v-if="turn.tools.length" class="mt-2 space-y-1 text-xs">
                                <li v-for="(t, i) in turn.tools" :key="i" class="flex flex-wrap items-baseline gap-x-2">
                                    <span class="font-mono">{{ t.tool }}</span>
                                    <span :class="t.status === 'completed' ? 'text-muted-foreground' : 'text-destructive'">{{ t.status }}</span>
                                    <span v-if="t.ms !== null" class="text-muted-foreground">{{ t.ms }} ms</span>
                                    <span v-if="t.subagent" class="text-muted-foreground">subagent</span>
                                    <span v-if="t.error" class="w-full truncate text-destructive">{{ t.error }}</span>
                                </li>
                            </ul>
                            <p v-else class="mt-1 text-xs text-muted-foreground">No tools called.</p>
                        </div>
                    </div>

                    <div v-else-if="tab === 'usage'" class="space-y-3">
                        <div class="flex items-center justify-between">
                            <p class="text-muted-foreground">Tokens used in this factory's conversations, by provider and model.</p>
                            <select v-model="usageDays" aria-label="Time range" class="rounded-md border bg-background px-1.5 py-0.5 text-xs">
                                <option value="7">Last 7 days</option>
                                <option value="30">Last 30 days</option>
                            </select>
                        </div>
                        <p v-if="!usageRows.length" class="text-muted-foreground">No replies in this time range.</p>
                        <table v-else class="w-full text-left text-xs">
                            <thead class="text-muted-foreground">
                                <tr><th class="py-1 font-medium">Provider · model</th><th class="py-1 text-right font-medium">Replies</th><th class="py-1 text-right font-medium">In</th><th class="py-1 text-right font-medium">Cached</th><th class="py-1 text-right font-medium">Out</th></tr>
                            </thead>
                            <tbody>
                                <tr v-for="r in usageRows" :key="r.provider + r.model" class="border-t">
                                    <td class="py-1.5">{{ r.provider }} · {{ r.model }}</td>
                                    <td class="py-1.5 text-right tabular-nums">{{ r.turns }}</td>
                                    <td class="py-1.5 text-right tabular-nums">{{ r.input.toLocaleString() }}</td>
                                    <td class="py-1.5 text-right tabular-nums">{{ r.cached.toLocaleString() }}</td>
                                    <td class="py-1.5 text-right tabular-nums">{{ r.output.toLocaleString() }}</td>
                                </tr>
                            </tbody>
                        </table>
                        <p class="text-xs text-muted-foreground">Counts only. For quota and cost, see the provider's own dashboard. Replies from before this was recorded are counted under the agent's current provider and model.</p>
                    </div>

                    <!-- Hotkeys -->
                    <div v-else-if="tab === 'theme'" class="space-y-4">
                        <div class="space-y-2">
                            <h3 class="font-medium">Mode</h3>
                            <p class="text-muted-foreground">Light, dark or follow your system. This applies to you in this browser.</p>
                            <AppearanceTabs />
                        </div>
                        <div v-if="base" class="space-y-2">
                            <h3 class="font-medium">Agent theme{{ settings?.agent ? ` · ${settings.agent.name}` : '' }}</h3>
                            <p class="text-muted-foreground">The palette of the workspace while this agent is open, for everyone. Give each agent its own to tell them apart.</p>
                            <div class="flex gap-2">
                                <Button v-for="t in ['default', 'midnight', 'deep-ocean', 'neon-blue', 'light-green', 'sunset']" :key="t" size="sm" :variant="theme === t ? 'default' : 'outline'" :disabled="!canManage" @click="router.patch(`${base}/theme`, { theme: t }, saved('Theme changed.'))">{{ t }}</Button>
                            </div>
                        </div>
                    </div>

                    <dl v-else class="grid grid-cols-[9rem_1fr] gap-y-2">
                        <template v-for="[key, what] in HOTKEYS" :key="key"><dt class="font-mono">{{ key }}</dt><dd>{{ what }}</dd></template>
                    </dl>
                </div>
            </div>
        </DialogContent>
    </Dialog>
</template>
