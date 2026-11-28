import { onBeforeUnmount, ref } from 'vue';
import { toast } from 'vue-sonner';

// Pictures attached to a message before it is sent: paste, drop or pick up to four. The server checks them again and
// turns an iPhone's HEIC photo into a JPEG, so here a HEIC file only needs to look like one.
export const MAX_PICTURES = 4;
const MAX_BYTES = 5 * 1024 * 1024;
const TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];
const HEIC_TYPES = ['image/heic', 'image/heif'];
export const PICTURE_ACCEPT =
    'image/png,image/jpeg,image/gif,image/webp,image/heic,image/heif,.heic,.heif';

/** Most browsers cannot show a HEIC file, and some do not even give it a type, so the name decides too. */
const isHeic = (file: File) =>
    HEIC_TYPES.includes(file.type) || /\.(heic|heif)$/i.test(file.name);

export type AttachedPicture = { file: File; url: string; heic: boolean };

export function usePictureAttachments() {
    const attached = ref<AttachedPicture[]>([]);
    const dragOver = ref(false);

    const addFiles = (files: File[]) => {
        for (const file of files) {
            const heic = isHeic(file);
            if (!heic && !TYPES.includes(file.type)) {
                toast.error(
                    `${file.name || 'That file'} is not a PNG, JPEG, GIF, WebP or HEIC picture.`,
                );
                continue;
            }
            if (file.size > MAX_BYTES) {
                toast.error(
                    `${file.name || 'That picture'} is larger than 5 MB.`,
                );
                continue;
            }
            if (attached.value.length >= MAX_PICTURES) {
                toast.error(`At most ${MAX_PICTURES} pictures in one message.`);
                break;
            }
            attached.value.push({
                file,
                url: URL.createObjectURL(file),
                heic,
            });
        }
    };
    const removeAttached = (index: number) => {
        URL.revokeObjectURL(attached.value[index].url);
        attached.value.splice(index, 1);
    };
    const clearAttached = () => {
        attached.value.forEach((a) => URL.revokeObjectURL(a.url));
        attached.value = [];
    };
    onBeforeUnmount(clearAttached);

    const onPaste = (event: ClipboardEvent) => {
        const pictures = [...(event.clipboardData?.files ?? [])].filter(
            (f) => f.type.startsWith('image/') || isHeic(f),
        );
        if (!pictures.length) return; // plain text pastes as usual
        event.preventDefault();
        addFiles(pictures);
    };
    const onDrop = (event: DragEvent) => {
        dragOver.value = false;
        addFiles([...(event.dataTransfer?.files ?? [])]);
    };
    const onPick = (event: Event) => {
        const input = event.target as HTMLInputElement;
        addFiles([...(input.files ?? [])]);
        input.value = '';
    };

    return {
        attached,
        dragOver,
        removeAttached,
        clearAttached,
        onPaste,
        onDrop,
        onPick,
    };
}
