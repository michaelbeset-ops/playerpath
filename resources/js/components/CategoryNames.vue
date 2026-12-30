<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { computed } from 'vue';

/**
 * Waar een school op beoordeelt, per positie.
 *
 * Gebruikt op het scherm Spelerskaart van de school en op Op maat in het
 * platformbeheer. Een vinkje is aan of uit; leeg laten is de standaardnaam, en
 * die staat er grijs in. De vrije plekken hebben geen vinkje: een naam invullen
 * is aanzetten.
 */
export interface Positie {
    key: string;
    label: string;
    categories: { key: string; default: string; name: string; extra: boolean; off: boolean }[];
}

const props = defineProps<{
    positions: Positie[];
    max: number;
    reportCount: number;
    errors: Record<string, string | undefined>;
}>();

const namen = defineModel<Record<string, string>>({ required: true });
const uit = defineModel<string[]>('off', { required: true });

const wissel = (key: string) => (uit.value = uit.value.includes(key) ? uit.value.filter((k) => k !== key) : [...uit.value, key]);

const aantal = computed(() =>
    Object.fromEntries(
        props.positions.map((p) => [
            p.key,
            p.categories.filter((c) => (c.extra ? (namen.value[c.key] ?? '').trim() !== '' : !uit.value.includes(c.key))).length,
        ]),
    ),
);
</script>

<template>
    <div>
        <div class="grid gap-5 sm:grid-cols-2">
            <fieldset v-for="positie in positions" :key="positie.key" class="min-w-0">
                <legend class="text-sm font-medium">
                    {{ positie.label }} <span class="font-normal text-muted-foreground">({{ aantal[positie.key] }} onderdelen)</span>
                </legend>
                <div class="mt-2 space-y-2">
                    <div v-for="c in positie.categories" :key="c.key">
                        <div class="flex items-center">
                            <label v-if="!c.extra" class="flex size-11 shrink-0 cursor-pointer items-center justify-start">
                                <input
                                    type="checkbox"
                                    class="size-5 accent-primary"
                                    :checked="!uit.includes(c.key)"
                                    :aria-label="c.default + ' gebruiken, ' + positie.label"
                                    @change="wissel(c.key)"
                                />
                            </label>
                            <span v-else class="w-11 shrink-0 pl-1 text-lg text-muted-foreground" aria-hidden="true">+</span>
                            <input
                                v-model="namen[c.key]"
                                type="text"
                                :maxlength="max"
                                :disabled="uit.includes(c.key)"
                                :placeholder="c.extra ? 'Zelf toevoegen' : c.default"
                                :aria-label="c.extra ? 'Eigen onderdeel, ' + positie.label : 'Eigen naam voor ' + c.default + ', ' + positie.label"
                                class="h-11 w-full min-w-0 rounded-lg border border-input bg-background px-3 text-base outline-none focus:border-primary disabled:line-through disabled:opacity-50 sm:text-sm"
                            />
                        </div>
                        <InputError class="mt-1" :message="errors['category_names.' + c.key]" />
                    </div>
                </div>
                <InputError class="mt-1" :message="errors['category_off.' + positie.key]" />
            </fieldset>
        </div>
        <p class="mt-3 text-xs text-muted-foreground">
            Een lege naam is de gewone naam.
            <template v-if="reportCount"
                >Er zijn al {{ reportCount }} rapporten. Geef je een onderdeel een andere naam, dan staan die cijfers onder de nieuwe naam. Zet je er een
                uit of bij, dan worden alle kaarten opnieuw berekend; uitgezette cijfers blijven bewaard.</template
            >
        </p>
    </div>
</template>
