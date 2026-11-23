import { ref } from 'vue';

export type ConfirmOptions = {
    title: string;
    description?: string;
    confirmLabel?: string;
    destructive?: boolean;
};
type Pending = Required<
    Pick<ConfirmOptions, 'title' | 'confirmLabel' | 'destructive'>
> & { description: string; resolve: (ok: boolean) => void };

// One confirmation at a time, shown by <ConfirmDialog /> in the app layout. It replaces the browser's confirm(), which
// freezes the whole page until it is answered.
export const pendingConfirm = ref<Pending | null>(null);

/** Ask before doing something. Resolves true when the person confirms and false when they cancel or close it. */
export function confirmAction(options: ConfirmOptions): Promise<boolean> {
    pendingConfirm.value?.resolve(false);

    return new Promise((resolve) => {
        pendingConfirm.value = {
            title: options.title,
            description: options.description ?? '',
            confirmLabel: options.confirmLabel ?? 'Confirm',
            destructive: options.destructive ?? false,
            resolve,
        };
    });
}

export function settleConfirm(ok: boolean): void {
    const pending = pendingConfirm.value;
    pendingConfirm.value = null;
    pending?.resolve(ok);
}
