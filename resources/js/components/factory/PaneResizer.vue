<script setup lang="ts">
// A draggable divider. It reports movement and does not know which pane it sizes.
const emit = defineEmits<{ move: [delta: number]; reset: [] }>();

function down(event: PointerEvent) {
    const target = event.currentTarget as HTMLElement;
    target.setPointerCapture(event.pointerId);
    let last = event.clientX;

    const move = (e: PointerEvent) => {
        emit('move', e.clientX - last);
        last = e.clientX;
    };
    const up = () => {
        target.removeEventListener('pointermove', move);
        target.removeEventListener('pointerup', up);
    };

    target.addEventListener('pointermove', move);
    target.addEventListener('pointerup', up);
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
