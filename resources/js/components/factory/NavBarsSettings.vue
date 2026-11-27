<script setup lang="ts">
import { MoveHorizontal, Plus, RotateCcw, Search } from '@lucide/vue';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useNavBars } from '@/composables/useNavBars';
import type { BarId, NavItem } from '@/lib/navbars';
import { BARS, NAV_ITEMS, SECTIONS, SPACER, navItem } from '@/lib/navbars';
import type { SettingsTab } from '@/composables/useFactoryLayout';
import { score } from '@/lib/palette';

defineProps<{ factoryName: string | null }>();
const emit = defineEmits<{ openTab: [tab: SettingsTab] }>();

const {
    itemsOf,
    placed,
    add,
    remove,
    move,
    resetBar,
    resetAll,
    sectionOrder,
    moveSection,
    resetSections,
} = useNavBars();

// The resources pane's sections, in the order a person drags them into. A harness decides whether each one shows.
const section = (id: string) => SECTIONS.find((s) => s.id === id)!;
const draggingSection = ref<number | null>(null);
const dropSection = (to: number) => {
    if (draggingSection.value !== null)
        moveSection(draggingSection.value, to);
    draggingSection.value = null;
};
const openHarness = () => {
    adding.value = null;
    emit('openTab', 'harness');
};

// Drag a piece within a bar or into another one. Dropping on a piece puts it before that piece; on the bar, at the end.
const dragging = ref<{ bar: BarId; index: number } | null>(null);
const over = ref<BarId | null>(null);
const drop = (bar: BarId, index: number) => {
    if (dragging.value)
        move(dragging.value.bar, dragging.value.index, bar, index);
    dragging.value = null;
    over.value = null;
};

const adding = ref<BarId | null>(null);
const addingLabel = computed(
    () => BARS.find((b) => b.id === adding.value)?.label ?? '',
);
const query = ref('');
const openAdd = (bar: BarId) => {
    query.value = '';
    adding.value = bar;
};
const groups = computed(() => {
    const matches = NAV_ITEMS.filter(
        (i) =>
            score(query.value, `${i.group} ${i.label} ${i.description}`) !==
            null,
    );
    const order: NavItem['group'][] = [
        'Agent controls',
        'Usage',
        'Settings shortcuts',
        'Layout',
    ];

    return order
        .map((group) => ({
            group,
            items: matches.filter((i) => i.group === group),
        }))
        .filter((g) => g.items.length);
});
const taken = (i: NavItem) => !i.repeatable && placed(i.id);
</script>

<template>
    <div class="space-y-6">
        <div class="flex items-start justify-between gap-4">
            <p class="max-w-prose text-muted-foreground">
                What sits in each bar after its title. Drag a piece to reorder
                it or move it to another bar, click one to move or hide it, and
                Add finds any item: agent controls, usage, settings shortcuts
                and spacers. This applies to you in this browser.
            </p>
            <Button
                size="sm"
                variant="ghost"
                class="shrink-0"
                data-testid="navbars-reset-all"
                @click="resetAll"
                ><RotateCcw class="size-3.5" /> Reset</Button
            >
        </div>

        <section
            v-for="b in BARS"
            :key="b.id"
            class="space-y-2"
            :data-testid="`navbars-${b.id}`"
        >
            <div class="flex items-center justify-between">
                <h3
                    class="text-xs font-medium tracking-wider text-muted-foreground uppercase"
                >
                    {{ b.label }}
                </h3>
                <span class="flex gap-1">
                    <Button
                        size="sm"
                        variant="ghost"
                        class="h-7"
                        @click="openAdd(b.id)"
                        ><Plus class="size-3.5" /> Add</Button
                    >
                    <Button
                        size="sm"
                        variant="ghost"
                        class="h-7"
                        :title="`Put the ${b.label.toLowerCase()} back as it was`"
                        @click="resetBar(b.id)"
                        ><RotateCcw class="size-3.5" /> Reset</Button
                    >
                </span>
            </div>
            <div
                class="flex min-h-11 items-center gap-1.5 rounded-md border p-1.5"
                :class="{ 'border-primary bg-muted/40': over === b.id }"
                @dragover.prevent="over = b.id"
                @dragleave="over = over === b.id ? null : over"
                @drop.prevent="drop(b.id, itemsOf(b.id).length)"
            >
                <span
                    v-if="b.title"
                    class="shrink-0 rounded border bg-muted px-2 py-1 text-xs font-medium"
                    title="The bar's title. It always comes first."
                    >{{
                        b.id === 'global' ? (factoryName ?? b.title) : b.title
                    }}</span
                >
                <p
                    v-if="!itemsOf(b.id).length"
                    class="px-2 text-xs text-muted-foreground"
                >
                    Nothing yet. Add an item or drag one here.
                </p>
                <DropdownMenu
                    v-for="(id, i) in itemsOf(b.id)"
                    :key="`${id}-${i}`"
                >
                    <DropdownMenuTrigger as-child>
                        <button
                            type="button"
                            draggable="true"
                            class="flex shrink-0 cursor-grab items-center justify-center gap-1 rounded border px-2 py-1 text-xs hover:bg-muted"
                            :class="{
                                'min-w-16 flex-1 border-dashed text-muted-foreground':
                                    id === SPACER,
                                'opacity-40':
                                    dragging?.bar === b.id &&
                                    dragging.index === i,
                            }"
                            :data-testid="`navbars-item-${id}`"
                            @dragstart="dragging = { bar: b.id, index: i }"
                            @dragend="((dragging = null), (over = null))"
                            @dragover.prevent.stop="over = b.id"
                            @drop.prevent.stop="drop(b.id, i)"
                        >
                            <MoveHorizontal
                                v-if="id === SPACER"
                                class="size-3"
                            />
                            {{ navItem(id)?.label }}
                        </button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="start" class="w-48">
                        <DropdownMenuLabel class="text-xs">{{
                            navItem(id)?.label
                        }}</DropdownMenuLabel>
                        <DropdownMenuItem
                            :disabled="i === 0"
                            @select="move(b.id, i, b.id, i - 1)"
                            >Move left</DropdownMenuItem
                        >
                        <DropdownMenuItem
                            :disabled="i === itemsOf(b.id).length - 1"
                            @select="move(b.id, i, b.id, i + 2)"
                            >Move right</DropdownMenuItem
                        >
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            v-for="to in BARS.filter((x) => x.id !== b.id)"
                            :key="to.id"
                            @select="
                                move(b.id, i, to.id, itemsOf(to.id).length)
                            "
                            >Move to {{ to.label }}</DropdownMenuItem
                        >
                        <DropdownMenuSeparator />
                        <DropdownMenuItem @select="remove(b.id, i)"
                            >Hide</DropdownMenuItem
                        >
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
            <div
                v-if="b.id === 'list'"
                class="space-y-1.5 pt-1"
                data-testid="navbars-sections"
            >
                <div class="flex items-center justify-between gap-2">
                    <p class="text-xs text-muted-foreground">
                        Sections, top to bottom. Drag to reorder. Each shows
                        when the agent has its harness on.
                        <button
                            type="button"
                            class="underline hover:text-foreground"
                            @click="openHarness"
                        >
                            Harness
                        </button>
                    </p>
                    <Button
                        size="sm"
                        variant="ghost"
                        class="h-7 shrink-0"
                        title="Put the sections back in their first order"
                        @click="resetSections"
                        ><RotateCcw class="size-3.5" /> Reset</Button
                    >
                </div>
                <div
                    class="flex flex-wrap items-center gap-1.5 rounded-md border p-1.5"
                    @dragover.prevent
                    @drop.prevent="dropSection(sectionOrder.length)"
                >
                    <DropdownMenu v-for="(id, i) in sectionOrder" :key="id">
                        <DropdownMenuTrigger as-child>
                            <button
                                type="button"
                                draggable="true"
                                class="shrink-0 cursor-grab rounded border px-2 py-1 text-xs hover:bg-muted"
                                :class="{ 'opacity-40': draggingSection === i }"
                                :title="section(id).description"
                                :data-testid="`navbars-section-${id}`"
                                @dragstart="draggingSection = i"
                                @dragend="draggingSection = null"
                                @dragover.prevent.stop
                                @drop.prevent.stop="dropSection(i)"
                            >
                                {{ section(id).label }}
                            </button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="start" class="w-56">
                            <DropdownMenuLabel class="text-xs">{{
                                section(id).description
                            }}</DropdownMenuLabel>
                            <DropdownMenuItem
                                :disabled="i === 0"
                                @select="moveSection(i, i - 1)"
                                >Move up</DropdownMenuItem
                            >
                            <DropdownMenuItem
                                :disabled="i === sectionOrder.length - 1"
                                @select="moveSection(i, i + 2)"
                                >Move down</DropdownMenuItem
                            >
                            <template v-if="section(id).harness">
                                <DropdownMenuSeparator />
                                <DropdownMenuItem @select="openHarness"
                                    >Switch on or off in Harness</DropdownMenuItem
                                >
                            </template>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>
            </div>
        </section>

        <Dialog
            :open="adding !== null"
            @update:open="(v: boolean) => !v && (adding = null)"
        >
            <DialogContent class="max-w-lg gap-3 p-4">
                <DialogHeader>
                    <DialogTitle>Add to {{ addingLabel }}</DialogTitle>
                    <DialogDescription class="sr-only"
                        >Pick an item to put at the end of the
                        bar.</DialogDescription
                    >
                </DialogHeader>
                <label
                    class="flex items-center gap-2 rounded-md border px-2 py-1.5 focus-within:ring-1 focus-within:ring-ring"
                >
                    <Search class="size-4 text-muted-foreground" />
                    <input
                        v-model="query"
                        class="min-w-0 flex-1 bg-transparent text-sm outline-none"
                        placeholder="Search items: tokens, model, settings…"
                        aria-label="Search items"
                    />
                </label>
                <p
                    v-if="adding === 'list'"
                    class="rounded-md border bg-muted/40 px-3 py-2 text-xs text-muted-foreground"
                    data-testid="navbars-sections-hint"
                >
                    Pages, conversations and work items are sections of the
                    pane, not bar items. Each shows when the agent has its
                    harness on, and you order them under Resources.
                    <button
                        type="button"
                        class="text-foreground underline"
                        @click="openHarness"
                    >
                        Open Harness
                    </button>
                </p>
                <div class="max-h-[60vh] space-y-4 overflow-y-auto pr-1">
                    <p
                        v-if="!groups.length"
                        class="text-sm text-muted-foreground"
                    >
                        Nothing matches.
                    </p>
                    <div v-for="g in groups" :key="g.group">
                        <p
                            class="pb-1 text-[11px] font-medium tracking-wider text-muted-foreground uppercase"
                        >
                            {{ g.group }}
                        </p>
                        <div
                            v-for="item in g.items"
                            :key="item.id"
                            class="flex items-center justify-between gap-3 py-1.5"
                        >
                            <span class="min-w-0 text-sm">
                                <span class="block font-medium">{{
                                    item.label
                                }}</span>
                                <span
                                    class="block text-xs text-muted-foreground"
                                    >{{ item.description }}</span
                                >
                            </span>
                            <span
                                v-if="taken(item)"
                                class="shrink-0 px-3 text-xs text-muted-foreground"
                                >Added</span
                            >
                            <Button
                                v-else
                                size="sm"
                                variant="outline"
                                class="shrink-0"
                                :data-testid="`navbars-add-${item.id}`"
                                @click="adding && add(adding, item.id)"
                                >Add</Button
                            >
                        </div>
                    </div>
                </div>
            </DialogContent>
        </Dialog>
    </div>
</template>
