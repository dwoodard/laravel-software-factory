<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { useEventListener, useStorage } from '@vueuse/core';
import {
    ChevronDown,
    ChevronRight,
    FileText,
    Folder,
    FolderOpen,
} from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import { confirmAction } from '@/composables/useConfirm';
import type { PageNode } from '@/types/factory';

const props = defineProps<{
    base: string;
    pages: PageNode[];
    selectedPageId: number | null;
    conversationId: string | null;
    /** Folded to its header, from the resources pane's remembered choice. */
    collapsed?: boolean;
}>();
const emit = defineEmits<{ 'update:collapsed': [value: boolean] }>();

type Row = {
    node: PageNode | null;
    depth: number;
    key: string;
    creating?: { kind: 'page' | 'folder' };
};

const expanded = useStorage<Record<string, boolean>>(
    `factory.expanded.${props.base}`,
    {},
);
const creating = ref<{
    kind: 'page' | 'folder';
    parentId: number | null;
} | null>(null);
const newTitle = ref('');
const renamingId = ref<number | null>(null);
const renameText = ref('');
const dragIds = ref<number[]>([]);
const dragging = computed(() => dragIds.value.length > 0);
const selected = ref<number[]>([]);
const anchor = ref<number | null>(null);
const dropTarget = ref<number | 'root' | null>(null);
const menu = ref<{
    x: number;
    y: number;
    node: PageNode | null;
    many: boolean;
} | null>(null);
const tree = ref<HTMLElement>();
let hoverTimer: ReturnType<typeof setTimeout> | undefined;

const byParent = computed(() => {
    const map = new Map<number, PageNode[]>();
    for (const p of props.pages)
        map.set(p.parent_id ?? 0, [...(map.get(p.parent_id ?? 0) ?? []), p]);

    return map;
});
const byId = computed(() => new Map(props.pages.map((p) => [p.id, p])));
const kids = (id: number) => byParent.value.get(id) ?? [];
const isOpen = (id: number) => !!expanded.value[id];

/** Every folder below this one, so a folder is never offered as a drop target inside itself. */
const inside = (id: number, seen = new Set<number>()): Set<number> => {
    for (const child of kids(id))
        if (!seen.has(child.id)) inside(child.id, seen.add(child.id));

    return seen;
};
const countInside = (id: number) => inside(id).size;

const isSelected = (id: number) => selected.value.includes(id);

/** Selected items minus any whose folder is also selected, because the folder carries them. */
const topLevel = (ids: number[]) =>
    ids.filter((id) => {
        for (
            let parent = byId.value.get(id)?.parent_id;
            parent;
            parent = byId.value.get(parent)?.parent_id ?? null
        )
            if (ids.includes(parent)) return false;

        return true;
    });

// The rows on screen, top to bottom: open folders show their children, and a new item gets an input row.
const rows = computed<Row[]>(() => {
    const out: Row[] = [];
    const walk = (parentId: number, depth: number) => {
        if (creating.value && (creating.value.parentId ?? 0) === parentId)
            out.push({
                node: null,
                depth,
                key: 'creating',
                creating: { kind: creating.value.kind },
            });
        for (const node of kids(parentId)) {
            out.push({ node, depth, key: String(node.id) });
            if (node.kind === 'folder' && isOpen(node.id))
                walk(node.id, depth + 1);
        }
    };
    walk(0, 0);

    return out;
});

const visibleIds = computed(() =>
    rows.value.flatMap((r) => (r.node ? [r.node.id] : [])),
);

// Forget anything that no longer exists.
watch(
    () => props.pages,
    () => (selected.value = selected.value.filter((id) => byId.value.has(id))),
);

// Keep the open page visible: open every folder above it.
watch(
    () => [props.selectedPageId, props.pages.length],
    () => {
        for (
            let id = byId.value.get(props.selectedPageId ?? -1)?.parent_id;
            id;
            id = byId.value.get(id)?.parent_id ?? null
        )
            expanded.value[id] = true;
    },
    { immediate: true },
);

const href = (page: number) => {
    const query = new URLSearchParams({ page: String(page) });
    if (props.conversationId) query.set('conversation', props.conversationId);

    return `${props.base}?${query}`;
};
// Closes the open page and keeps the open conversation.
const unselect = () =>
    router.get(
        props.base,
        props.conversationId ? { conversation: props.conversationId } : {},
        { preserveScroll: true },
    );
const open = (node: PageNode) => {
    if (node.kind === 'folder') expanded.value[node.id] = !isOpen(node.id);
    else router.get(href(node.id), {}, { preserveScroll: true });
};

// Click selects one. Shift-click selects everything from the last click to here. Cmd or Ctrl-click adds or removes one.
const onRowClick = (event: MouseEvent, node: PageNode) => {
    if (event.shiftKey && anchor.value !== null) {
        const from = visibleIds.value.indexOf(anchor.value);
        const to = visibleIds.value.indexOf(node.id);
        if (from !== -1 && to !== -1) {
            selected.value = visibleIds.value.slice(
                Math.min(from, to),
                Math.max(from, to) + 1,
            );

            return;
        }
    }
    if (event.metaKey || event.ctrlKey) {
        selected.value = isSelected(node.id)
            ? selected.value.filter((id) => id !== node.id)
            : [...selected.value, node.id];
        anchor.value = node.id;

        return;
    }
    selected.value = [node.id];
    anchor.value = node.id;
    open(node);
};

// --- create ---------------------------------------------------------------------------------------------
const startCreate = async (
    kind: 'page' | 'folder',
    parentId: number | null,
) => {
    closeMenu();
    // A new page or folder is typed in the list, so a folded list opens for it.
    if (props.collapsed) emit('update:collapsed', false);
    if (parentId) expanded.value[parentId] = true;
    creating.value = { kind, parentId };
    newTitle.value = '';
    await nextTick();
    (
        tree.value?.querySelector('[data-new-input]') as HTMLInputElement | null
    )?.focus();
};
const create = () => {
    const where = creating.value;
    const title = newTitle.value.trim();
    if (!where || !title) return (creating.value = null);
    creating.value = null;
    router.post(
        `${props.base}/pages`,
        { title, kind: where.kind, parent_id: where.parentId },
        { preserveScroll: true },
    );
};

// --- rename / duplicate / delete ----------------------------------------------------------------------------
const startRename = async (node: PageNode) => {
    closeMenu();
    renamingId.value = node.id;
    renameText.value = node.title;
    await nextTick();
    const input = tree.value?.querySelector(
        '[data-rename-input]',
    ) as HTMLInputElement | null;
    input?.focus();
    input?.select();
};
const finishRename = (save: boolean) => {
    const id = renamingId.value;
    const title = renameText.value.trim();
    renamingId.value = null;
    if (!save || id === null || !title || title === byId.value.get(id)?.title)
        return;
    router.patch(
        `${props.base}/pages/${id}`,
        { title },
        { preserveScroll: true },
    );
};
const duplicate = (node: PageNode) => {
    closeMenu();
    router.post(
        `${props.base}/pages/${node.id}/duplicate`,
        {},
        { preserveScroll: true },
    );
};
const remove = async (node: PageNode) => {
    closeMenu();
    const n = countInside(node.id);
    const ok = await confirmAction({
        title: `Delete "${node.title}"?`,
        description: n
            ? `This also deletes the ${n} item${n === 1 ? '' : 's'} inside it.`
            : 'This cannot be undone.',
        confirmLabel: 'Delete',
        destructive: true,
    });
    if (!ok) return;
    router.delete(`${props.base}/pages/${node.id}`, { preserveScroll: true });
};

const removeSelected = async () => {
    closeMenu();
    const ids = topLevel(selected.value);
    const total = ids.reduce((sum, id) => sum + 1 + countInside(id), 0);
    if (!ids.length) return;
    const ok = await confirmAction({
        title: `Delete ${total} item${total === 1 ? '' : 's'}?`,
        description:
            total > ids.length
                ? 'Folders are deleted with everything inside them.'
                : 'This cannot be undone.',
        confirmLabel: 'Delete',
        destructive: true,
    });
    if (!ok) return;
    router.delete(`${props.base}/page-batch`, {
        data: { ids },
        preserveScroll: true,
        onSuccess: () => (selected.value = []),
    });
};

// --- drag and drop ----------------------------------------------------------------------------------------
const canDrop = (target: PageNode | 'root') => {
    if (!dragIds.value.length) return false;
    if (target === 'root')
        return dragIds.value.some(
            (id) => byId.value.get(id)?.parent_id !== null,
        );
    if (
        target.kind !== 'folder' ||
        dragIds.value.includes(target.id) ||
        dragIds.value.some((id) => inside(id).has(target.id))
    )
        return false;

    return dragIds.value.some(
        (id) => byId.value.get(id)?.parent_id !== target.id,
    );
};
const onDragStart = (event: DragEvent, node: PageNode) => {
    // Dragging something that is not selected selects just it. Dragging a selected item takes the whole selection.
    if (!isSelected(node.id)) {
        selected.value = [node.id];
        anchor.value = node.id;
    }
    dragIds.value = topLevel(selected.value);
    event.dataTransfer?.setData('text/plain', dragIds.value.join(','));
    if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move';
};
const onDragEnd = () => {
    dragIds.value = [];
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
    if (target !== 'root' && !isOpen(target.id))
        hoverTimer = setTimeout(() => (expanded.value[target.id] = true), 700);
};
const onDrop = (event: DragEvent, target: PageNode | 'root') => {
    event.preventDefault();
    const ids = dragIds.value;
    const allowed = canDrop(target);
    onDragEnd();
    if (!ids.length || !allowed) return;
    if (target !== 'root') expanded.value[target.id] = true;
    router.patch(
        `${props.base}/page-batch/move`,
        { ids, parent_id: target === 'root' ? null : target.id },
        {
            preserveScroll: true,
            onError: (errors) => toast.error(String(Object.values(errors)[0])),
        },
    );
};

// --- context menu -------------------------------------------------------------------------------------------
const closeMenu = () => (menu.value = null);
const onContext = (event: MouseEvent) => {
    event.preventDefault();
    const id = Number(
        (event.target as HTMLElement)
            .closest('[data-page-id]')
            ?.getAttribute('data-page-id'),
    );
    const node = id ? (byId.value.get(id) ?? null) : null;
    // Right-clicking something outside the selection selects just it. Inside a selection, the menu is for all of it.
    if (node && !isSelected(node.id)) {
        selected.value = [node.id];
        anchor.value = node.id;
    }
    const many = !!node && selected.value.length > 1;
    // Keep the menu inside the window.
    menu.value = {
        x: Math.min(event.clientX, window.innerWidth - 200),
        y: Math.min(event.clientY, window.innerHeight - 220),
        node,
        many,
    };
};
useEventListener(document, 'pointerdown', (event: PointerEvent) => {
    if (
        menu.value &&
        !(event.target as HTMLElement).closest('[data-page-menu]')
    )
        closeMenu();
});
useEventListener(
    window,
    'keydown',
    (event: KeyboardEvent) => event.key === 'Escape' && closeMenu(),
);

// --- keyboard ---------------------------------------------------------------------------------------------------
const onRowKey = (event: KeyboardEvent, node: PageNode) => {
    if (renamingId.value !== null) return;
    const rowEls = [
        ...(tree.value?.querySelectorAll('[data-page-id]') ?? []),
    ] as HTMLElement[];
    const index = rowEls.findIndex(
        (el) => el.getAttribute('data-page-id') === String(node.id),
    );
    const move = (to: number) =>
        rowEls[Math.max(0, Math.min(rowEls.length - 1, to))]?.focus();

    // Shift with the arrows grows the selection from where you started.
    const extend = (to: number) => {
        const target = rowEls[Math.max(0, Math.min(rowEls.length - 1, to))];
        if (!target) return;
        target.focus();
        const from = visibleIds.value.indexOf(anchor.value ?? node.id);
        const end = visibleIds.value.indexOf(
            Number(target.getAttribute('data-page-id')),
        );
        if (from !== -1 && end !== -1)
            selected.value = visibleIds.value.slice(
                Math.min(from, end),
                Math.max(from, end) + 1,
            );
    };

    if (event.key === 'Enter') open(node);
    else if (event.key === 'F2') startRename(node);
    else if (event.key === 'Escape') selected.value = [node.id];
    else if (event.key === 'Delete' || event.key === 'Backspace') {
        if (selected.value.length > 1 && isSelected(node.id)) removeSelected();
        else remove(node);
    } else if (event.key === 'ArrowDown' && event.shiftKey) extend(index + 1);
    else if (event.key === 'ArrowUp' && event.shiftKey) extend(index - 1);
    else if (event.key === 'ArrowDown') move(index + 1);
    else if (event.key === 'ArrowUp') move(index - 1);
    else if (event.key === 'ArrowRight' && node.kind === 'folder')
        expanded.value[node.id] = true;
    else if (
        event.key === 'ArrowLeft' &&
        node.kind === 'folder' &&
        isOpen(node.id)
    )
        expanded.value[node.id] = false;
    else if (event.key === 'ArrowLeft' && node.parent_id)
        (
            tree.value?.querySelector(
                `[data-page-id="${node.parent_id}"]`,
            ) as HTMLElement | null
        )?.focus();
    else return;

    event.preventDefault();
};
</script>

<template>
    <div
        ref="tree"
        class="flex shrink-0 flex-col"
        :class="{ 'min-h-24': !collapsed }"
        role="tree"
        aria-label="Pages"
        aria-multiselectable="true"
        @contextmenu="onContext"
    >
        <header
            class="flex items-center justify-between border-b px-4 py-2 text-sm font-semibold"
            :class="{ 'bg-primary/10': dropTarget === 'root' }"
            @dragover="onDragOver($event, 'root')"
            @drop="onDrop($event, 'root')"
        >
            <button
                type="button"
                class="flex items-center gap-1 font-semibold"
                :aria-expanded="!collapsed"
                data-testid="section-toggle-pages"
                @click="emit('update:collapsed', !collapsed)"
            >
                <component
                    :is="collapsed ? ChevronRight : ChevronDown"
                    class="size-3.5 text-muted-foreground"
                />
                Pages
            </button>
            <span class="ml-3 flex shrink-0 gap-2 text-xs font-normal">
                <button
                    v-if="selectedPageId"
                    type="button"
                    class="text-muted-foreground underline hover:text-foreground"
                    data-testid="page-unselect"
                    @click="unselect"
                >
                    Unselect
                </button>
                <button class="underline" @click="startCreate('page', null)">
                    page
                </button>
                <button class="underline" @click="startCreate('folder', null)">
                    folder
                </button>
            </span>
        </header>
        <div v-show="!collapsed" class="flex flex-col">

        <div
            v-if="selected.length > 1"
            class="flex items-center justify-between gap-2 border-b bg-muted/40 px-4 py-1.5 text-xs"
            role="status"
        >
            <span class="text-muted-foreground"
                >{{ selected.length }} selected</span
            >
            <span class="flex gap-3">
                <button
                    type="button"
                    class="text-destructive underline"
                    @click="removeSelected"
                >
                    Delete {{ selected.length }}…
                </button>
                <button
                    type="button"
                    class="text-muted-foreground underline hover:text-foreground"
                    @click="selected = []"
                >
                    Clear
                </button>
            </span>
        </div>

        <p
            v-if="!pages.length && !creating"
            class="px-4 py-3 text-sm text-muted-foreground"
        >
            No pages yet. Right-click to add one.
        </p>

        <template v-for="row in rows" :key="row.key">
            <form
                v-if="row.creating"
                class="flex items-center gap-2 border-b py-1 pr-2"
                :style="{ paddingLeft: `${row.depth * 16 + 16}px` }"
                @submit.prevent="create"
            >
                <component
                    :is="row.creating.kind === 'folder' ? Folder : FileText"
                    class="size-4 shrink-0 text-muted-foreground"
                />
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
                :aria-expanded="
                    row.node.kind === 'folder' ? isOpen(row.node.id) : undefined
                "
                :aria-selected="isSelected(row.node.id)"
                aria-multiselectable="true"
                class="flex cursor-pointer items-center gap-1.5 border-b py-1.5 pr-3 text-sm outline-none select-none hover:bg-muted focus-visible:bg-muted"
                :class="{
                    'bg-muted': row.node.id === selectedPageId,
                    'bg-primary/10':
                        isSelected(row.node.id) && dropTarget !== row.node.id,
                    'bg-primary/20 ring-1 ring-primary/50 ring-inset':
                        dropTarget === row.node.id,
                    'opacity-50': dragIds.includes(row.node.id),
                }"
                :style="{ paddingLeft: `${row.depth * 16 + 8}px` }"
                @click="onRowClick($event, row.node)"
                @keydown="onRowKey($event, row.node)"
                @dragstart="onDragStart($event, row.node)"
                @dragend="onDragEnd"
                @dragover="onDragOver($event, row.node)"
                @drop="onDrop($event, row.node)"
            >
                <template v-if="row.node.kind === 'folder'">
                    <component
                        :is="isOpen(row.node.id) ? ChevronDown : ChevronRight"
                        class="size-4 shrink-0 text-muted-foreground"
                    />
                    <component
                        :is="isOpen(row.node.id) ? FolderOpen : Folder"
                        class="size-4 shrink-0 text-muted-foreground"
                    />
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
                <span
                    v-else
                    class="min-w-0 flex-1 truncate"
                    :class="{ 'font-medium': row.node.kind === 'folder' }"
                    >{{ row.node.title }}</span
                >
            </div>
        </template>

        <!-- The space under the list: drop here for the top level, or right-click for the root menu. -->
        <div
            class="min-h-10 flex-1 px-4 py-2 text-xs text-muted-foreground"
            :class="{ 'bg-primary/10': dropTarget === 'root' }"
            @click="selected = []"
            @dragover="onDragOver($event, 'root')"
            @drop="onDrop($event, 'root')"
        >
            <span v-if="dragging">Drop here to move to the top level</span>
        </div>

        <div
            v-if="menu"
            data-page-menu
            role="menu"
            class="fixed z-50 min-w-44 rounded-md border bg-popover py-1 text-sm text-popover-foreground shadow-md"
            :style="{ left: `${menu.x}px`, top: `${menu.y}px` }"
        >
            <template v-if="!menu.node">
                <button
                    role="menuitem"
                    class="block w-full px-3 py-1.5 text-left hover:bg-muted"
                    @click="startCreate('page', null)"
                >
                    New page
                </button>
                <button
                    role="menuitem"
                    class="block w-full px-3 py-1.5 text-left hover:bg-muted"
                    @click="startCreate('folder', null)"
                >
                    New folder
                </button>
            </template>
            <template v-else-if="menu.many">
                <p class="px-3 py-1 text-xs text-muted-foreground">
                    {{ selected.length }} selected. Drag them onto a folder to
                    move them.
                </p>
                <button
                    role="menuitem"
                    class="block w-full px-3 py-1.5 text-left hover:bg-muted"
                    @click="
                        selected = [menu.node.id];
                        closeMenu();
                    "
                >
                    Select only this one
                </button>
                <div class="my-1 border-t" />
                <button
                    role="menuitem"
                    class="block w-full px-3 py-1.5 text-left text-destructive hover:bg-muted"
                    @click="removeSelected"
                >
                    Delete {{ selected.length }} items…
                </button>
            </template>
            <template v-else>
                <button
                    v-if="menu.node.kind === 'page'"
                    role="menuitem"
                    class="block w-full px-3 py-1.5 text-left hover:bg-muted"
                    @click="
                        open(menu.node);
                        closeMenu();
                    "
                >
                    Open
                </button>
                <template v-else>
                    <button
                        role="menuitem"
                        class="block w-full px-3 py-1.5 text-left hover:bg-muted"
                        @click="startCreate('page', menu.node.id)"
                    >
                        New page here
                    </button>
                    <button
                        role="menuitem"
                        class="block w-full px-3 py-1.5 text-left hover:bg-muted"
                        @click="startCreate('folder', menu.node.id)"
                    >
                        New folder here
                    </button>
                </template>
                <div class="my-1 border-t" />
                <button
                    role="menuitem"
                    class="flex w-full justify-between px-3 py-1.5 text-left hover:bg-muted"
                    @click="startRename(menu.node)"
                >
                    Rename <kbd class="text-xs text-muted-foreground">F2</kbd>
                </button>
                <button
                    v-if="menu.node.kind === 'page'"
                    role="menuitem"
                    class="block w-full px-3 py-1.5 text-left hover:bg-muted"
                    @click="duplicate(menu.node)"
                >
                    Duplicate
                </button>
                <button
                    role="menuitem"
                    class="block w-full px-3 py-1.5 text-left text-destructive hover:bg-muted"
                    @click="remove(menu.node)"
                >
                    Delete…
                </button>
            </template>
        </div>
        </div>
    </div>
</template>
