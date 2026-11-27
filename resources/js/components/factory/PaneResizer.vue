<script setup lang="ts">
// A draggable divider. It does not know which pane it sizes. A drag reports how far the pointer is from where it started,
// so a pane that stopped at its limit follows the pointer again as soon as the pointer comes back, instead of drifting
// away from it. A step from the keyboard reports the step.
const emit = defineEmits<{ start: []; drag: [offset: number]; move: [delta: number]; reset: [] }>();

function down(event: PointerEvent) {
    const target = event.currentTarget as HTMLElement;
    target.setPointerCapture(event.pointerId);
    const from = event.clientX;
    emit('start');
    document.body.style.userSelect = 'none';

    const move = (e: PointerEvent) => emit('drag', e.clientX - from);
    // However the drag ends, released, cancelled or the capture lost, it ends once and leaves nothing behind.
    const end = () => {
        target.removeEventListener('pointermove', move);
        target.removeEventListener('pointerup', end);
        target.removeEventListener('pointercancel', end);
        target.removeEventListener('lostpointercapture', end);
        document.body.style.userSelect = '';
    };

    target.addEventListener('pointermove', move);
    target.addEventListener('pointerup', end);
    target.addEventListener('pointercancel', end);
    target.addEventListener('lostpointercapture', end);
}

function key(event: KeyboardEvent) {
    const step = event.shiftKey ? 48 : 12;
    if (event.key === 'ArrowLeft') emit('move', -step);
    else if (event.key === 'ArrowRight') emit('move', step);
    else return;
    event.preventDefault();
}
</script>

<template>
    <div
        role="separator"
        aria-orientation="vertical"
        tabindex="0"
        title="Drag to resize. Double-click to reset."
        class="group relative w-1.5 cursor-col-resize bg-border transition hover:bg-primary/60 focus-visible:bg-primary/70 focus-visible:outline-none active:bg-primary"
        @pointerdown.prevent="down"
        @dblclick="emit('reset')"
        @keydown="key"
    >
        <span
            class="absolute top-1/2 left-1/2 h-10 w-0.5 -translate-x-1/2 -translate-y-1/2 rounded-full bg-muted-foreground/50 transition group-hover:bg-primary-foreground/80 group-focus-visible:bg-primary-foreground/80"
        />
    </div>
</template>
