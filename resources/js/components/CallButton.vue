<script setup lang="ts">
import { Phone } from 'lucide-vue-next';

/** Bellen met de school, met één tik. Alleen als de school dat aanzette. */
defineProps<{ phone: string; name: string }>();
</script>

<template>
    <a
        :href="'tel:' + phone.replace(/[^+\d]/g, '')"
        class="flex min-h-11 items-center gap-3 rounded-xl border border-border bg-card p-3 text-sm shadow-sm transition hover:border-primary"
    >
        <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary"><Phone class="size-5" /></span>
        <span class="min-w-0">
            <span class="block font-medium">Bel {{ name }}</span>
            <span class="tabular block text-xs text-muted-foreground">{{ phone }}</span>
        </span>
    </a>
</template>
