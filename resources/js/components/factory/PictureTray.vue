<script setup lang="ts">
import { X } from '@lucide/vue';
import type { AttachedPicture } from '@/composables/usePictureAttachments';

// The pictures waiting to go with a message. A HEIC photo shows as a labelled tile: most browsers cannot draw it, and
// the server turns it into a JPEG when it is sent.
defineProps<{ pictures: AttachedPicture[] }>();
defineEmits<{ remove: [index: number] }>();
</script>

<template>
    <ul
        v-if="pictures.length"
        class="mb-2 flex flex-wrap gap-2"
        data-testid="picture-tray"
    >
        <li v-for="(p, i) in pictures" :key="p.url" class="relative">
            <span
                v-if="p.heic"
                class="flex size-14 flex-col items-center justify-center rounded-md border bg-muted text-[10px] text-muted-foreground"
                :title="p.file.name"
                >HEIC<span class="max-w-12 truncate">{{
                    p.file.name
                }}</span></span
            >
            <img
                v-else
                :src="p.url"
                alt="Picture to send"
                class="size-14 rounded-md border object-cover"
            />
            <button
                type="button"
                class="absolute -top-1.5 -right-1.5 rounded-full border bg-background p-0.5 text-muted-foreground hover:text-foreground"
                aria-label="Remove picture"
                @click="$emit('remove', i)"
            >
                <X class="size-3" />
            </button>
        </li>
    </ul>
</template>
