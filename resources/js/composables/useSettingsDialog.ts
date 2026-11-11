import { useStorage } from '@vueuse/core';
import { ref } from 'vue';
import type { SettingsTab } from '@/composables/useFactoryLayout';

// One settings popup for the whole app. A factory page sets `currentFactory` while it is open. Everywhere else the popup
// uses the factory you used last.
const open = ref(false);
const tab = ref<SettingsTab>('agent');
const currentFactory = ref<string | null>(null);
const lastFactory = useStorage<string | null>('factory.lastFactory', null);

export function useSettingsDialog() {
    const openSettings = (to?: SettingsTab) => {
        if (to) tab.value = to;
        open.value = true;
    };

    return { open, tab, currentFactory, lastFactory, openSettings };
}
