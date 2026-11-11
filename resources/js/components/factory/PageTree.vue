<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { useEventListener, useStorage } from '@vueuse/core';
import { ChevronDown, ChevronRight, FileText, Folder, FolderOpen } from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import type { PageNode } from '@/types/factory';

const props = defineProps<{ base: string; pages: PageNode[]; selectedPageId: number | null; conversationId: string | null }>();

type Row = { node: PageNode | null; depth: number; key: string; creating?: { kind: 'page' | 'folder' } };

const expanded = useStorage<Record<string, boolean>>(`lsf.expanded.${props.base}`, {});
const creating = ref<{ kind: 'page' | 'folder'; parentId: number | null } | null>(null);
const newTitle = ref('');
const renamingId = ref<number | null>(null);
const renameText = ref('');
const dragging = ref<number | null>(null);
const dropTarget = ref<number | 'root' | null>(null);
const menu = ref<{ x: number; y: number; node: PageNode | null } | null>(null);
const tree = ref<HTMLElement>();
let hoverTimer: ReturnType<typeof setTimeout> | undefined;

const byParent = computed(() => {
    const map = new Map<number, PageNode[]>();
    for (const p of props.pages) map.set(p.parent_id ?? 0, [...(map.get(p.parent_id ?? 0) ?? []), p]);

    return map;
});
const byId = computed(() => new Map(props.pages.map((p) => [p.id, p])));
const kids = (id: number) => byParent.value.get(id) ?? [];
const isOpen = (id: number) => !!expanded.value[id];

/** Every folder below this one, so a folder is never offered as a drop target inside itself. */
const inside = (id: number, seen = new Set<number>()): Set<number> => {
    for (const child of kids(id)) if (!seen.has(child.id)) inside(child.id, seen.add(child.id));

    return seen;
};
const countInside = (id: number) => inside(id).size;

// The rows on screen, top to bottom: open folders show their children, and a new item gets an input row.
const rows = computed<Row[]>(() => {
    const out: Row[] = [];
    const walk = (parentId: number, depth: number) => {
        if (creating.value && (creating.value.parentId ?? 0) === parentId) out.push({ node: null, depth, key: 'creating', creating: { kind: creating.value.kind } });
        for (const node of kids(parentId)) {
            out.push({ node, depth, key: String(node.id) });
            if (node.kind === 'folder' && isOpen(node.id)) walk(node.id, depth + 1);
        }
    };
    walk(0, 0);

    return out;
});

// Keep the open page visible: open every folder above it.
watch(() => [props.selectedPageId, props.pages.length], () => {
    for (let id = byId.value.get(props.selectedPageId ?? -1)?.parent_id; id; id = byId.value.get(id)?.parent_id ?? null) expanded.value[id] = true;
}, { immediate: true });

const href = (page: number) => {
    const query = new URLSearchParams({ page: String(page) });
    if (props.conversationId) query.set('conversation', props.conversationId);

    return `${props.base}?${query}`;
};
const open = (node: PageNode) => {
    if (node.kind === 'folder') expanded.value[node.id] = !isOpen(node.id);
    else router.get(href(node.id), {}, { preserveScroll: true });
};

// --- create ---------------------------------------------------------------------------------------------
const startCreate = async (kind: 'page' | 'folder', parentId: number | null) => {
    closeMenu();
    if (parentId) expanded.value[parentId] = true;
    creating.value = { kind, parentId };
    newTitle.value = '';
    await nextTick();
    (tree.value?.querySelector('[data-new-input]') as HTMLInputElement | null)?.focus();
};
const create = () => {
    const where = creating.value;
    const title = newTitle.value.trim();
    if (!where || !title) return (creating.value = null);
    creating.value = null;
    router.post(`${props.base}/pages`, { title, kind: where.kind, parent_id: where.parentId }, { preserveScroll: true });
};

// --- rename / duplicate / delete ----------------------------------------------------------------------------
const startRename = async (node: PageNode) => {
    closeMenu();
    renamingId.value = node.id;
    renameText.value = node.title;
    await nextTick();
    const input = tree.value?.querySelector('[data-rename-input]') as HTMLInputElement | null;
    input?.focus();
    input?.select();
};
const finishRename = (save: boolean) => {
    const id = renamingId.value;
    const title = renameText.value.trim();
    renamingId.value = null;
    if (!save || id === null || !title || title === byId.value.get(id)?.title) return;
    router.patch(`${props.base}/pages/${id}`, { title }, { preserveScroll: true });
};
const duplicate = (node: PageNode) => {
    closeMenu();
    router.post(`${props.base}/pages/${node.id}/duplicate`, {}, { preserveScroll: true });
};
const remove = (node: PageNode) => {
    closeMenu();
    const n = countInside(node.id);
    if (!confirm(`Delete "${node.title}"${n ? ` and the ${n} item${n === 1 ? '' : 's'} inside it` : ''}?`)) return;
    router.delete(`${props.base}/pages/${node.id}`, { preserveScroll: true });
};

// --- drag and drop ----------------------------------------------------------------------------------------
const canDrop = (target: PageNode | 'root') => {
    const id = dragging.value;
    if (id === null) return false;
    if (target === 'root') return byId.value.get(id)?.parent_id !== null;
    if (target.kind !== 'folder' || target.id === id || inside(id).has(target.id)) return false;

    return byId.value.get(id)?.parent_id !== target.id;
};
const onDragStart = (event: DragEvent, node: PageNode) => {
    dragging.value = node.id;
    event.dataTransfer?.setData('text/plain', String(node.id));
    if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move';
};
const onDragEnd = () => {
    dragging.value = null;
    dropTarget.value = null;
    clearTimeout(hoverTimer);
};
const onDragOver = (event: DragEvent, target: PageNode | 'root') => {
    if (!canDrop(target)) return;
    event.preventDefault();
    const key = target === 'root' ? 'root' : target.id;
    if (dropTarget.value === key) return;
    dropTarget.value = key;
    clearTimeout(hoverTimer);
    // Hovering over a closed folder opens it, so you can drop deeper.
    if (target !== 'root' && !isOpen(target.id)) hoverTimer = setTimeout(() => (expanded.value[target.id] = true), 700);
};
const onDrop = (event: DragEvent, target: PageNode | 'root') => {
    event.preventDefault();
    const id = dragging.value;
    const allowed = canDrop(target);
    onDragEnd();
    if (id === null || !allowed) return;
    if (target !== 'root') expanded.value[target.id] = true;
    router.patch(`${props.base}/pages/${id}/move`, { parent_id: target === 'root' ? null : target.id }, {
        preserveScroll: true,
        onError: (errors) => alert(Object.values(errors)[0]),
    });
};

// --- context menu -------------------------------------------------------------------------------------------
const closeMenu = () => (menu.value = null);
const onContext = (event: MouseEvent) => {
    event.preventDefault();
    const id = Number((event.target as HTMLElement).closest('[data-page-id]')?.getAttribute('data-page-id'));
    const node = id ? byId.value.get(id) ?? null : null;
    // Keep the menu inside the window.
    menu.value = { x: Math.min(event.clientX, window.innerWidth - 200), y: Math.min(event.clientY, window.innerHeight - 220), node };
};
useEventListener(document, 'pointerdown', (event: PointerEvent) => {
    if (menu.value && !(event.target as HTMLElement).closest('[data-page-menu]')) closeMenu();
});
useEventListener(window, 'keydown', (event: KeyboardEvent) => event.key === 'Escape' && closeMenu());

// --- keyboard ---------------------------------------------------------------------------------------------------
const onRowKey = (event: KeyboardEvent, node: PageNode) => {
    if (renamingId.value !== null) return;
    const rowEls = [...(tree.value?.querySelectorAll('[data-page-id]') ?? [])] as HTMLElement[];
    const index = rowEls.findIndex((el) => el.getAttribute('data-page-id') === String(node.id));
    const move = (to: number) => rowEls[Math.max(0, Math.min(rowEls.length - 1, to))]?.focus();

    if (event.key === 'Enter') open(node);
    else if (event.key === 'F2') startRename(node);
    else if (event.key === 'Delete' || event.key === 'Backspace') remove(node);
    else if (event.key === 'ArrowDown') move(index + 1);
    else if (event.key === 'ArrowUp') move(index - 1);
    else if (event.key === 'ArrowRight' && node.kind === 'folder') expanded.value[node.id] = true;
    else if (event.key === 'ArrowLeft' && node.kind === 'folder' && isOpen(node.id)) expanded.value[node.id] = false;
    else if (event.key === 'ArrowLeft' && node.parent_id) (tree.value?.querySelector(`[data-page-id="${node.parent_id}"]`) as HTMLElement | null)?.focus();
    else return;

    event.preventDefault();
};
</script>

<template>
    <div ref="tree" class="flex min-h-24 flex-col" role="tree" aria-label="Pages" @contextmenu="onContext">
        <header
            class="flex items-center justify-between border-b px-4 py-2 text-sm font-semibold"
            :class="{ 'bg-primary/10': dropTarget === 'root' }"
            @dragover="onDragOver($event, 'root')"
            @drop="onDrop($event, 'root')"
        >
            Pages
            <span class="flex gap-2 text-xs font-normal">
                <button class="underline" @click="startCreate('page', null)">page</button>
                <button class="underline" @click="startCreate('folder', null)">folder</button>
            </span>
        </header>

        <p v-if="!pages.length && !creating" class="px-4 py-3 text-sm text-muted-foreground">No pages yet. Right-click to add one.</p>

        <template v-for="row in rows" :key="row.key">
            <form v-if="row.creating" class="flex items-center gap-2 border-b py-1 pr-2" :style="{ paddingLeft: `${row.depth * 16 + 16}px` }" @submit.prevent="create">
                <component :is="row.creating.kind === 'folder' ? Folder : FileText" class="size-4 shrink-0 text-muted-foreground" />
                <input
                    v-model="newTitle"
                    data-new-input
                    class="min-w-0 flex-1 rounded-md border bg-background px-2 py-0.5 text-sm"
                    :placeholder="`New ${row.creating.kind} name`"
                    @keydown.esc.prevent="creating = null"
                    @blur="create"
                />
            </form>

            <div
                v-else-if="row.node"
                :data-page-id="row.node.id"
                role="treeitem"
                tabindex="0"
                draggable="true"
                :aria-expanded="row.node.kind === 'folder' ? isOpen(row.node.id) : undefined"
                :aria-selected="row.node.id === selectedPageId"
                class="flex cursor-pointer items-center gap-1.5 border-b py-1.5 pr-3 text-sm outline-none select-none hover:bg-muted focus-visible:bg-muted"
                :class="{
                    'bg-muted': row.node.id === selectedPageId,
                    'bg-primary/15 ring-1 ring-primary/40 ring-inset': dropTarget === row.node.id,
                    'opacity-50': dragging === row.node.id,
                }"
                :style="{ paddingLeft: `${row.depth * 16 + 8}px` }"
                @click="open(row.node)"
                @keydown="onRowKey($event, row.node)"
                @dragstart="onDragStart($event, row.node)"
                @dragend="onDragEnd"
                @dragover="onDragOver($event, row.node)"
                @drop="onDrop($event, row.node)"
            >
                <template v-if="row.node.kind === 'folder'">
                    <component :is="isOpen(row.node.id) ? ChevronDown : ChevronRight" class="size-4 shrink-0 text-muted-foreground" />
                    <component :is="isOpen(row.node.id) ? FolderOpen : Folder" class="size-4 shrink-0 text-muted-foreground" />
                </template>
                <template v-else>
                    <span class="size-4 shrink-0" />
                    <FileText class="size-4 shrink-0 text-muted-foreground" />
                </template>

                <input
                    v-if="renamingId === row.node.id"
                    v-model="renameText"
                    data-rename-input
                    class="min-w-0 flex-1 rounded-md border bg-background px-1.5 py-0.5 text-sm"
                    @click.stop
                    @keydown.enter.prevent="finishRename(true)"
                    @keydown.esc.prevent.stop="finishRename(false)"
                    @blur="finishRename(true)"
                />
                <span v-else class="min-w-0 flex-1 truncate" :class="{ 'font-medium': row.node.kind === 'folder' }">{{ row.node.title }}</span>
            </div>
        </template>

        <!-- The space under the list: drop here for the top level, or right-click for the root menu. -->
        <div
            class="min-h-10 flex-1 px-4 py-2 text-xs text-muted-foreground"
            :class="{ 'bg-primary/10': dropTarget === 'root' }"
            @dragover="onDragOver($event, 'root')"
            @drop="onDrop($event, 'root')"
        >
            <span v-if="dragging !== null">Drop here to move to the top level</span>
        </div>

        <div v-if="menu" data-page-menu role="menu" class="fixed z-50 min-w-44 rounded-md border bg-popover py-1 text-sm text-popover-foreground shadow-md" :style="{ left: `${menu.x}px`, top: `${menu.y}px` }">
            <template v-if="!menu.node">
                <button role="menuitem" class="block w-full px-3 py-1.5 text-left hover:bg-muted" @click="startCreate('page', null)">New page</button>
                <button role="menuitem" class="block w-full px-3 py-1.5 text-left hover:bg-muted" @click="startCreate('folder', null)">New folder</button>
            </template>
            <template v-else>
                <button v-if="menu.node.kind === 'page'" role="menuitem" class="block w-full px-3 py-1.5 text-left hover:bg-muted" @click="open(menu.node); closeMenu()">Open</button>
                <template v-else>
                    <button role="menuitem" class="block w-full px-3 py-1.5 text-left hover:bg-muted" @click="startCreate('page', menu.node.id)">New page here</button>
                    <button role="menuitem" class="block w-full px-3 py-1.5 text-left hover:bg-muted" @click="startCreate('folder', menu.node.id)">New folder here</button>
                </template>
                <div class="my-1 border-t" />
                <button role="menuitem" class="flex w-full justify-between px-3 py-1.5 text-left hover:bg-muted" @click="startRename(menu.node)">Rename <kbd class="text-xs text-muted-foreground">F2</kbd></button>
                <button v-if="menu.node.kind === 'page'" role="menuitem" class="block w-full px-3 py-1.5 text-left hover:bg-muted" @click="duplicate(menu.node)">Duplicate</button>
                <button role="menuitem" class="block w-full px-3 py-1.5 text-left text-destructive hover:bg-muted" @click="remove(menu.node)">Delete…</button>
            </template>
        </div>
    </div>
</template>
