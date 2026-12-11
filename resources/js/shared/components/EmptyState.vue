<script setup lang="ts">
/**
 * What a panel says when it has nothing to show ("No runs in this range").
 * `centered` is for a panel that would otherwise collapse to a few pixels.
 */
withDefaults(defineProps<{ centered?: boolean }>(), { centered: false })
</script>

<template>
    <div class="text-sm text-zinc-500" :class="centered ? 'py-6 text-center' : ''">
        <slot />
    </div>
</template>
