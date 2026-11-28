<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { Paperclip } from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import ClampedBlock from '@/components/factory/ClampedBlock.vue';
import MarkdownContent from '@/components/factory/MarkdownContent.vue';
import PictureTray from '@/components/factory/PictureTray.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import {
    MAX_PICTURES,
    PICTURE_ACCEPT,
    usePictureAttachments,
} from '@/composables/usePictureAttachments';
import { ago } from '@/lib/time';
import type { RoomView, TeamMember } from '@/types/factory';

// A team conversation: one thread every member in it reads. The person posts as themselves and names who must answer.
const props = defineProps<{
    base: string;
    room: RoomView;
    me: string;
    canManage?: boolean;
    /** How many lines of each message to show before "Show all": the open agent's chat setting. */
    lines?: number;
    /** The whole team, so members that are not in the conversation yet can be brought in. */
    team?: TeamMember[];
}>();

const text = ref('');
const box = ref<HTMLTextAreaElement>();
const end = ref<HTMLElement>();
const sending = ref(false);
const {
    attached,
    dragOver,
    removeAttached,
    clearAttached,
    onPaste,
    onDrop,
    onPick,
} = usePictureAttachments();
const picker = ref<HTMLInputElement>();
const viewing = ref<{ url: string; name: string } | null>(null);
const canPost = computed(
    () =>
        (text.value.trim() !== '' || attached.value.length > 0) &&
        !sending.value,
);

const failed = (e: Record<string, string>) =>
    toast.error(String(Object.values(e)[0] ?? 'Could not do that.'));

const send = () => {
    if (!canPost.value) return;
    sending.value = true;
    router.post(
        `${props.base}/rooms/${props.room.ref}/messages`,
        { text: text.value, images: attached.value.map((a) => a.file) },
        {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                text.value = '';
                clearAttached();
            },
            onError: failed,
            onFinish: () => (sending.value = false),
        },
    );
};

// Mention puts the next member's handle at the end of the message, so a click or two names who must answer.
const mention = (handle: string) => {
    text.value = `${text.value}${text.value && !text.value.endsWith(' ') ? ' ' : ''}@${handle} `;
    box.value?.focus();
};

const change = (data: { title?: string; status?: string }) =>
    router.patch(`${props.base}/rooms/${props.room.ref}`, data, {
        preserveScroll: true,
        onError: failed,
    });
const rename = () => {
    const title = window.prompt('Rename this conversation', props.room.title);
    if (title && title.trim() && title !== props.room.title)
        change({ title: title.trim() });
};

const handles = computed(() => props.room.members.map((m) => m.handle));
// A member's name opens that member in the agent pane, with this conversation still open, so the person can talk to it.
const memberHref = (handle: string) =>
    `${props.base}?m=${encodeURIComponent(handle)}&open=${props.room.ref}`;
// Team members that are not in this conversation yet. One click brings one in.
const outside = computed(() =>
    (props.team ?? []).filter((m) => !handles.value.includes(m.handle)),
);
const dismiss = (handle: string) =>
    router.delete(`${props.base}/rooms/${props.room.ref}/members/${handle}`, {
        preserveScroll: true,
        onError: failed,
    });
const invite = (handle: string) =>
    router.post(
        `${props.base}/rooms/${props.room.ref}/members`,
        { handles: [handle] },
        { preserveScroll: true, onError: failed },
    );
// The message text with its mentions marked, so who was asked stands out.
const parts = (body: string) =>
    body.split(/(@[a-z0-9][a-z0-9-]*)/gi).map((piece) => ({
        piece,
        mention:
            piece.startsWith('@') &&
            (piece.toLowerCase() === '@all' ||
                handles.value.includes(piece.slice(1).toLowerCase())),
    }));

watch(
    () => props.room.messages.length,
    () => nextTick(() => end.value?.scrollIntoView({ block: 'end' })),
    { immediate: true },
);
</script>

<template>
    <section
        class="flex min-h-0 flex-col"
        aria-label="Team conversation"
        data-testid="team-room"
    >
        <header
            class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 border-b px-4 py-2 text-sm"
        >
            <span class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
                <strong class="truncate">{{ room.title }}</strong>
                <span class="rounded border px-1.5 py-0.5 text-[11px]">{{
                    room.status
                }}</span>
                <span class="text-xs text-muted-foreground"
                    >{{ room.ref }}, {{ room.group ? 'group' : 'direct' }}</span
                >
                <span
                    v-for="m in room.members"
                    :key="m.handle"
                    class="rounded border px-1.5 py-0.5 text-[11px]"
                    :class="
                        m.role === 'lead'
                            ? 'border-primary/60 text-foreground'
                            : 'text-muted-foreground'
                    "
                    :title="m.handle"
                    ><Link
                        :href="memberHref(m.handle)"
                        preserve-scroll
                        class="hover:underline"
                        :title="`Talk to ${m.name}`"
                        :data-testid="`room-member-${m.handle}`"
                        >{{ m.name }}</Link
                    ><button
                        v-if="m.role !== 'lead'"
                        type="button"
                        class="ml-1 text-muted-foreground hover:text-destructive"
                        :aria-label="`Remove ${m.name} from this conversation`"
                        :title="`Remove ${m.name} from this conversation`"
                        data-testid="room-dismiss"
                        @click="dismiss(m.handle)"
                    >
                        ×
                    </button></span
                >
                <button
                    v-for="m in outside"
                    :key="`add-${m.handle}`"
                    type="button"
                    class="rounded border border-dashed px-1.5 py-0.5 text-[11px] text-muted-foreground hover:border-solid hover:text-foreground"
                    :title="`Add ${m.name} to this conversation`"
                    data-testid="room-invite"
                    @click="invite(m.handle)"
                >
                    + {{ m.name }}
                </button>
                <span
                    v-if="room.working"
                    class="flex items-center gap-1 text-xs text-muted-foreground"
                    ><span
                        class="size-1.5 animate-pulse rounded-full bg-emerald-500"
                    />answering</span
                >
            </span>
            <span v-if="canManage" class="flex gap-1">
                <Button size="sm" variant="ghost" @click="rename"
                    >Rename</Button
                >
                <Button
                    size="sm"
                    variant="ghost"
                    @click="
                        change({
                            status:
                                room.status === 'closed' ? 'open' : 'closed',
                        })
                    "
                    >{{ room.status === 'closed' ? 'Reopen' : 'Close' }}</Button
                >
                <Button
                    size="sm"
                    variant="ghost"
                    @click="change({ status: 'archived' })"
                    >Archive</Button
                >
            </span>
        </header>

        <div class="min-h-0 flex-1 space-y-3 overflow-y-auto p-4">
            <article
                v-for="m in room.messages"
                :key="m.id"
                class="rounded-md border px-3 py-2 text-sm"
                :class="{ 'bg-primary/5': m.role === 'person' }"
                data-testid="room-message"
            >
                <p class="mb-1 flex flex-wrap items-center gap-x-2 text-xs">
                    <Link
                        v-if="m.handle"
                        :href="memberHref(m.handle)"
                        preserve-scroll
                        class="rounded border px-1.5 py-0.5 font-medium hover:bg-muted"
                        :class="m.role === 'lead' ? 'border-primary/60' : ''"
                        :title="`Talk to ${m.author}`"
                        data-testid="room-message-author"
                        >{{ m.author }}</Link
                    >
                    <span
                        v-else
                        class="rounded border px-1.5 py-0.5 font-medium"
                        :class="
                            m.role === 'lead'
                                ? 'border-primary/60'
                                : m.role === 'person'
                                  ? 'border-amber-500/60'
                                  : ''
                        "
                        >{{ m.author }}</span
                    >
                    <span class="text-muted-foreground"
                        >to
                        {{ m.to.length ? m.to.join(', ') : 'everyone in it' }}
                        · {{ ago(m.at) }}</span
                    >
                </p>
                <p v-if="m.role === 'person'" class="whitespace-pre-wrap">
                    <template v-for="(p, i) in parts(m.text)" :key="i"
                        ><strong v-if="p.mention">{{ p.piece }}</strong
                        ><template v-else>{{ p.piece }}</template></template
                    >
                </p>
                <ClampedBlock v-else :lines="lines ?? 0">
                    <MarkdownContent :source="m.text" />
                </ClampedBlock>
                <div
                    v-if="m.images?.length"
                    class="mt-2 flex flex-wrap gap-2"
                    data-testid="room-pictures"
                >
                    <button
                        v-for="img in m.images"
                        :key="img.url"
                        type="button"
                        class="overflow-hidden rounded-md border"
                        aria-label="View picture"
                        @click="viewing = img"
                    >
                        <img
                            :src="img.url"
                            alt="Attached picture"
                            loading="lazy"
                            class="max-h-32 max-w-full object-cover"
                        />
                    </button>
                </div>
                <p
                    v-if="m.work"
                    class="mt-1 text-[11px] text-muted-foreground"
                    :title="m.work"
                    data-testid="room-work"
                >
                    {{
                        m.work.startsWith('No tool calls')
                            ? 'No tools used, so unchecked'
                            : m.work
                    }}
                </p>
            </article>
            <p
                v-if="!room.messages.length"
                class="text-sm text-muted-foreground"
            >
                Nothing has been said here yet.
            </p>
            <div ref="end" />
        </div>

        <form
            class="border-t p-3"
            :class="{
                'bg-primary/5 ring-2 ring-primary/40 ring-inset': dragOver,
            }"
            @submit.prevent="send"
            @dragover.prevent="dragOver = true"
            @dragleave="dragOver = false"
            @drop.prevent="onDrop"
        >
            <PictureTray :pictures="attached" @remove="removeAttached" />
            <p
                class="mb-2 flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground"
            >
                <span>Reaches</span>
                <button
                    v-for="m in room.members"
                    :key="m.handle"
                    type="button"
                    class="rounded border px-1.5 py-0.5 hover:bg-muted"
                    :title="`Mention @${m.handle}`"
                    @click="mention(m.handle)"
                >
                    {{ m.name }}
                </button>
                <span>everyone in it reads it.</span>
                <button
                    type="button"
                    class="ml-auto rounded border px-1.5 py-0.5 hover:bg-muted"
                    @click="mention('all')"
                >
                    @all
                </button>
            </p>
            <div class="flex items-end gap-2">
                <textarea
                    ref="box"
                    v-model="text"
                    rows="2"
                    maxlength="8000"
                    class="min-w-0 flex-1 resize-none rounded-md border bg-background px-2 py-1.5 text-sm"
                    :placeholder="`Post as ${me}. @ names who must answer: ${room.members.map((m) => '@' + m.handle).join(', ')}, @all`"
                    aria-label="Message to the team conversation"
                    @paste="onPaste"
                    @keydown.enter.exact.prevent="send"
                />
                <button
                    type="button"
                    class="mb-1 text-muted-foreground hover:text-foreground disabled:opacity-50"
                    :disabled="attached.length >= MAX_PICTURES"
                    aria-label="Attach pictures"
                    title="Attach pictures (or paste or drop them)"
                    @click="picker?.click()"
                >
                    <Paperclip class="size-4" />
                </button>
                <input
                    ref="picker"
                    type="file"
                    :accept="PICTURE_ACCEPT"
                    multiple
                    class="hidden"
                    aria-label="Pictures to attach"
                    @change="onPick"
                />
                <Button type="submit" size="sm" :disabled="!canPost"
                    >Post</Button
                >
            </div>
        </form>

        <Dialog
            :open="!!viewing"
            @update:open="(open: boolean) => !open && (viewing = null)"
        >
            <DialogContent class="sm:max-w-3xl">
                <DialogTitle class="sr-only">Picture</DialogTitle>
                <img
                    v-if="viewing"
                    :src="viewing.url"
                    alt="Attached picture"
                    class="mx-auto max-h-[80vh] rounded-md"
                />
            </DialogContent>
        </Dialog>
    </section>
</template>
