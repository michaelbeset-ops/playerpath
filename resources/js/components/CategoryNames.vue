<script setup lang="ts">
import InputError from '@/components/InputError.vue';

/**
 * De zes onderdelen per positie, met een eigen naam.
 *
 * Gebruikt op het scherm Spelerskaart van de school en op Op maat in het
 * platformbeheer. Leeg laten is de standaardnaam; die staat er grijs in, zodat
 * je ziet wat er gebeurt als je niets doet.
 */
export interface Positie {
    key: string;
    label: string;
    categories: { key: string; default: string; name: string }[];
}

defineProps<{
    positions: Positie[];
    max: number;
    reportCount: number;
    errors: Record<string, string | undefined>;
}>();

const namen = defineModel<Record<string, string>>({ required: true });
</script>

<template>
    <div>
        <div class="grid gap-5 sm:grid-cols-2">
            <fieldset v-for="positie in positions" :key="positie.key" class="min-w-0">
                <legend class="text-sm font-medium">{{ positie.label }}</legend>
                <div class="mt-2 space-y-2">
                    <div v-for="c in positie.categories" :key="c.key">
                        <input
                            v-model="namen[c.key]"
                            type="text"
                            :maxlength="max"
                            :placeholder="c.default"
                            :aria-label="'Eigen naam voor ' + c.default + ', ' + positie.label"
                            class="h-11 w-full rounded-lg border border-input bg-background px-3 text-base outline-none focus:border-primary sm:text-sm"
                        />
                        <InputError class="mt-1" :message="errors['category_names.' + c.key]" />
                    </div>
                </div>
            </fieldset>
        </div>
        <p class="mt-3 text-xs text-muted-foreground">
            Leeg laten is de gewone naam.
            <template v-if="reportCount"
                >Er zijn al {{ reportCount }} rapporten: die cijfers staan daarna onder de nieuwe naam. Kies dus een andere naam voor hetzelfde
                onderdeel, geen nieuw onderdeel.</template
            >
        </p>
    </div>
</template>
