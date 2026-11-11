<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { HOTKEYS } from '@/composables/useFactoryLayout';
import type { SettingsTab } from '@/composables/useFactoryLayout';
import type { ActivityView, ApprovalView, CronView, SettingsPayload } from '@/types/factory';

const open = defineModel<boolean>('open', { required: true });
const tab = defineModel<SettingsTab>('tab', { required: true });

const props = defineProps<{
    base: string;
    canManage: boolean;
    settings?: SettingsPayload;
    approvals?: ApprovalView[];
    activity?: ActivityView[];
    cron?: CronView[];
    errors: Record<string, string>;
}>();
const emit = defineEmits<{ refresh: [] }>();

const tabs: [SettingsTab, string][] = [
    ['agent', 'Agent'], ['model', 'Model'], ['context', 'Context'], ['tools', 'Tools'],
    ['cron', 'Cron'], ['approvals', 'Approvals'], ['activity', 'Activity'], ['hotkeys', 'Hotkeys'],
];

const form = ref({ name: '', instructions: '', provider: '', model: '', reasoning: '', window: 8192, compact: 70, force: 90, bar: 'inline' });
const cronForm = ref({ name: '', schedule: '*/15 * * * *', prompt: '' });
const toolSearch = ref('');
type ModelOption = { id: string; tools: boolean | null };
type ProviderList = { name: string; local: boolean; configured: boolean; models: ModelOption[] };
const providers = ref<ProviderList[]>([]);
const loadingModels = ref(false);
const modelFilter = ref('');

watch(
    () => props.settings?.agent,
    (a) => {
        if (!a) return;
        form.value = {
            name: a.name, instructions: a.instructions ?? '', provider: a.provider ?? '', model: a.model ?? '', reasoning: a.reasoning ?? '',
            window: a.context.window, compact: a.context.compact_at_pct, force: a.context.force_at_pct, bar: a.context.bar,
        };
    },
    { immediate: true },
);

async function loadModels(refresh = false) {
    loadingModels.value = true;
    try {
        const res = await fetch(`${props.base}/models${refresh ? '?refresh=1' : ''}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (res.ok) providers.value = (await res.json()).providers;
    } finally {
        loadingModels.value = false;
    }
}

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
const filteredTools = computed(() => (props.settings?.tools ?? []).filter((t) => t.name.toLowerCase().includes(toolSearch.value.toLowerCase())));
const options = { preserveScroll: true, preserveState: true, onSuccess: () => emit('refresh') };

const saveAgent = (data: Parameters<typeof router.patch>[1]) => router.patch(`${props.base}/agent`, data, options);
const saveTools = (tools: { id: number; enabled: boolean }[]) => router.put(`${props.base}/agent/tools`, { tools }, options);
const toggleTool = (id: number, enabled: boolean) =>
    saveTools((props.settings?.tools ?? []).map((t) => ({ id: t.id, enabled: t.id === id ? enabled : t.enabled })));

const addCron = () => router.post(`${props.base}/cron`, cronForm.value, { ...options, onSuccess: () => { cronForm.value.name = ''; cronForm.value.prompt = ''; emit('refresh'); } });
const toggleCron = (job: CronView) => router.patch(`${props.base}/cron/${job.id}`, { enabled: !job.enabled }, options);
const runCron = (job: CronView) => router.post(`${props.base}/cron/${job.id}/run`, {}, options);
const removeCron = (job: CronView) => confirm(`Delete "${job.name}"?`) && router.delete(`${props.base}/cron/${job.id}`, options);
const decide = (approval: ApprovalView, decision: 'approve' | 'deny') => router.post(`${props.base}/approvals/${approval.id}/decide`, { decision }, options);

const at = (v: string | null) => (v ? new Date(v).toLocaleString() : 'never');
const err = (key: string) => props.errors[key];
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[85vh] w-[min(56rem,95vw)] max-w-none overflow-hidden p-0 sm:max-w-none">
            <DialogHeader class="border-b px-6 py-4">
                <DialogTitle>Factory settings</DialogTitle>
            </DialogHeader>

            <div class="grid min-h-[28rem] grid-cols-[11rem_minmax(0,1fr)]">
                <nav class="border-r py-2" aria-label="Settings sections">
                    <button
                        v-for="[id, label] in tabs"
                        :key="id"
                        class="block w-full px-5 py-2 text-left text-sm hover:bg-muted"
                        :class="{ 'bg-muted font-medium': tab === id }"
                        @click="tab = id"
                    >
                        {{ label }}
                    </button>
                    <a href="/settings/appearance" class="mt-2 block border-t px-5 py-2 text-sm text-muted-foreground hover:bg-muted">Theme</a>
                </nav>

                <div class="max-h-[calc(85vh-5rem)] overflow-y-auto p-6 text-sm">
                    <p v-if="!canManage && ['agent', 'model', 'context', 'tools', 'cron'].includes(tab)" class="mb-4 rounded-md border p-3 text-muted-foreground">
                        Only a project owner can change these settings.
                    </p>
                    <p v-if="Object.keys(errors).length" class="mb-4 text-destructive">{{ Object.values(errors)[0] }}</p>

                    <!-- Agent: name and prompt -->
                    <form v-if="tab === 'agent'" class="space-y-3" @submit.prevent="saveAgent({ name: form.name, instructions: form.instructions })">
                        <label class="block">Name<input v-model="form.name" class="mt-1 w-full rounded-md border bg-background px-2 py-1" /></label>
                        <label class="block">Prompt (the agent's mission, instructions and boundaries)
                            <textarea v-model="form.instructions" rows="10" class="mt-1 w-full rounded-md border bg-background px-2 py-1" />
                        </label>
                        <Button type="submit" :disabled="!canManage">Save</Button>
                    </form>

                    <!-- Model -->
                    <form v-else-if="tab === 'model'" class="space-y-3" @submit.prevent="saveAgent({ provider: form.provider || null, model: form.model || null, reasoning: form.reasoning || null })">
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
                                <label for="lsf-model">Model</label>
                                <button type="button" class="text-xs underline" :disabled="loadingModels" @click="loadModels(true)">{{ loadingModels ? 'Loading…' : 'Reload list' }}</button>
                            </div>
                            <input v-if="modelOptions.length > 12" v-model="modelFilter" class="mt-1 w-full rounded-md border bg-background px-2 py-1" placeholder="Filter models" aria-label="Filter models" />
                            <select id="lsf-model" v-model="form.model" class="mt-1 w-full rounded-md border bg-background px-2 py-1">
                                <option value="">Default{{ settings?.agent?.defaults.model && !form.provider ? ` (${settings.agent.defaults.model})` : '' }}</option>
                                <option v-for="m in visibleModels" :key="m.id" :value="m.id">{{ m.id }}{{ m.tools === false ? ' · no tools' : '' }}</option>
                            </select>
                            <p v-if="!loadingModels && !modelOptions.length" class="mt-1 text-xs text-muted-foreground">
                                No models were listed for this provider. Check that it is running or that its key is set, then reload.
                            </p>
                        </div>

                        <label class="block">Reasoning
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
                        <p class="text-muted-foreground">Tools the agent may use. Tool execution is not built yet, so this records what is allowed.</p>
                        <input v-model="toolSearch" placeholder="Search tools" class="w-full rounded-md border bg-background px-2 py-1" aria-label="Search tools" />
                        <p v-if="!settings?.tools.length" class="text-muted-foreground">No tools are registered.</p>
                        <label v-for="t in filteredTools" :key="t.id" class="flex items-start gap-3 rounded-md border p-3">
                            <input type="checkbox" :checked="t.enabled" :disabled="!canManage" class="mt-1" @change="toggleTool(t.id, ($event.target as HTMLInputElement).checked)" />
                            <span><span class="font-medium">{{ t.name }}</span> <span class="text-xs text-muted-foreground">v{{ t.version }}{{ t.approved ? '' : ' · not approved' }}</span>
                                <span v-if="t.description" class="block text-muted-foreground">{{ t.description }}</span></span>
                        </label>
                    </div>

                    <!-- Cron -->
                    <div v-else-if="tab === 'cron'" class="space-y-4">
                        <p class="text-muted-foreground">Scheduled prompts become work items on a schedule (UTC). The scheduler must be running (<code>just schedule</code>).</p>
                        <article v-for="job in cron ?? []" :key="job.id" class="rounded-md border p-3">
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-medium">{{ job.name }} <code class="text-xs text-muted-foreground">{{ job.schedule }}</code></span>
                                <span class="flex items-center gap-2">
                                    <label class="flex items-center gap-1 text-xs"><input type="checkbox" :checked="job.enabled" :disabled="!canManage" @change="toggleCron(job)" /> on</label>
                                    <Button size="sm" variant="outline" @click="runCron(job)">Run now</Button>
                                    <Button size="sm" variant="ghost" :disabled="!canManage" @click="removeCron(job)">Delete</Button>
                                </span>
                            </div>
                            <p class="mt-1 text-muted-foreground">{{ job.prompt }}</p>
                            <p class="mt-1 text-xs text-muted-foreground">Last run: {{ at(job.last_run_at) }}</p>
                        </article>
                        <p v-if="!(cron ?? []).length" class="text-muted-foreground">No scheduled jobs.</p>
                        <form class="space-y-2 border-t pt-4" @submit.prevent="addCron">
                            <h3 class="font-medium">New scheduled job</h3>
                            <input v-model="cronForm.name" placeholder="Name" class="w-full rounded-md border bg-background px-2 py-1" required />
                            <input v-model="cronForm.schedule" placeholder="Cron expression" class="w-full rounded-md border bg-background px-2 py-1 font-mono" required />
                            <textarea v-model="cronForm.prompt" rows="3" placeholder="Prompt" class="w-full rounded-md border bg-background px-2 py-1" required />
                            <p v-if="err('schedule')" class="text-destructive">{{ err('schedule') }}</p>
                            <Button type="submit" :disabled="!canManage">Add</Button>
                        </form>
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

                    <!-- Hotkeys -->
                    <dl v-else class="grid grid-cols-[9rem_1fr] gap-y-2">
                        <template v-for="[key, what] in HOTKEYS" :key="key"><dt class="font-mono">{{ key }}</dt><dd>{{ what }}</dd></template>
                    </dl>
                </div>
            </div>
        </DialogContent>
    </Dialog>
</template>
