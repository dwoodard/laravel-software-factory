import { useIntervalFn } from '@vueuse/core';
import { ref, watch } from 'vue';
import type { ModelLoadState } from '@/types/factory';

/**
 * Follows a local model's load while `active` is true. The model is the agent's own unless one is named. The server sends
 * its own clock with every answer, so `offset` lets a timer count from `started_at` without trusting this computer's clock.
 */
export function useModelLoad(
    base: () => string,
    active: () => boolean,
    model: () => { provider: string; model: string } | null = () => null,
) {
    const load = ref<ModelLoadState | null>(null);
    const offset = ref(0);

    const check = async () => {
        const named = model();
        const query = named
            ? `?${new URLSearchParams({ provider: named.provider, model: named.model })}`
            : '';
        try {
            const response = await fetch(`${base()}/model-load${query}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            if (!response.ok) return;
            const data = await response.json();
            load.value = data.load;
            offset.value = data.now - Date.now() / 1000;
        } catch {
            // A missed check is fine. The next one comes in a moment.
        }
    };

    const { pause, resume } = useIntervalFn(check, 800, { immediate: false });
    watch(
        active,
        (on) => {
            if (on) {
                void check();
                resume();
            } else {
                pause();
            }
        },
        { immediate: true },
    );

    return { load, offset, check };
}
