<script setup lang="ts">
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { pendingConfirm, settleConfirm } from '@/composables/useConfirm';

const open = computed({
    get: () => pendingConfirm.value !== null,
    set: (value: boolean) => !value && settleConfirm(false),
});
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            v-if="pendingConfirm"
            class="sm:max-w-md"
            :show-close-button="false"
        >
            <DialogHeader>
                <DialogTitle>{{ pendingConfirm.title }}</DialogTitle>
                <DialogDescription v-if="pendingConfirm.description">{{
                    pendingConfirm.description
                }}</DialogDescription>
            </DialogHeader>
            <DialogFooter>
                <Button variant="outline" @click="settleConfirm(false)"
                    >Cancel</Button
                >
                <Button
                    :variant="
                        pendingConfirm.destructive ? 'destructive' : 'default'
                    "
                    @click="settleConfirm(true)"
                    >{{ pendingConfirm.confirmLabel }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
