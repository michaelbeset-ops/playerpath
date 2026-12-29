<script setup lang="ts">
import { ChevronLeft, ChevronRight } from 'lucide-vue-next';
import { computed, ref } from 'vue';

/**
 * Een gewone maandkalender waarin je de dagen aantikt die uitkomen. Meerdere
 * dagen mag: hoe meer keus, hoe sneller de school een moment vindt.
 *
 * Datums gaan als 'jjjj-mm-dd' en worden met de hand opgebouwd; via
 * toISOString() schuift een dag in onze tijdzone een dag terug.
 */
const props = withDefaults(defineProps<{ max?: number; months?: number }>(), { max: 10, months: 6 });
const gekozen = defineModel<string[]>({ required: true });

const vandaag = new Date();
const iso = (d: Date) => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
const vandaagIso = iso(vandaag);

const verschuiving = ref(0);
const eerste = computed(() => new Date(vandaag.getFullYear(), vandaag.getMonth() + verschuiving.value, 1));
const titel = computed(() => eerste.value.toLocaleDateString('nl-NL', { month: 'long', year: 'numeric' }));

// Maandag vooraan; getDay() begint op zondag.
const leeg = computed(() => (eerste.value.getDay() + 6) % 7);
const dagen = computed(() => {
    const aantal = new Date(eerste.value.getFullYear(), eerste.value.getMonth() + 1, 0).getDate();
    return Array.from({ length: aantal }, (_, i) => {
        const datum = new Date(eerste.value.getFullYear(), eerste.value.getMonth(), i + 1);
        const waarde = iso(datum);
        return {
            waarde,
            nummer: i + 1,
            voorbij: waarde < vandaagIso,
            naam: datum.toLocaleDateString('nl-NL', { weekday: 'long', day: 'numeric', month: 'long' }),
        };
    });
});

const isGekozen = (waarde: string) => gekozen.value.includes(waarde);
const vol = computed(() => gekozen.value.length >= props.max);

const wissel = (waarde: string) => {
    gekozen.value = isGekozen(waarde) ? gekozen.value.filter((d) => d !== waarde) : [...gekozen.value, waarde].sort();
};

const weekdagen = ['ma', 'di', 'wo', 'do', 'vr', 'za', 'zo'];
</script>

<template>
    <div>
        <div class="flex items-center justify-between">
            <button
                type="button"
                :disabled="verschuiving === 0"
                class="inline-flex size-11 items-center justify-center rounded-lg border border-border transition hover:border-primary disabled:opacity-30"
                aria-label="Vorige maand"
                @click="verschuiving--"
            >
                <ChevronLeft class="size-5" />
            </button>
            <p class="font-medium first-letter:uppercase" aria-live="polite">{{ titel }}</p>
            <button
                type="button"
                :disabled="verschuiving >= months - 1"
                class="inline-flex size-11 items-center justify-center rounded-lg border border-border transition hover:border-primary disabled:opacity-30"
                aria-label="Volgende maand"
                @click="verschuiving++"
            >
                <ChevronRight class="size-5" />
            </button>
        </div>

        <div class="mt-2 grid grid-cols-7 gap-1 text-center">
            <span v-for="dag in weekdagen" :key="dag" class="py-1 text-xs text-muted-foreground">{{ dag }}</span>
            <span v-for="n in leeg" :key="'leeg' + n"></span>
            <button
                v-for="dag in dagen"
                :key="dag.waarde"
                type="button"
                :disabled="dag.voorbij || (vol && !isGekozen(dag.waarde))"
                :aria-pressed="isGekozen(dag.waarde)"
                :aria-label="dag.naam"
                class="tabular h-11 rounded-lg text-sm transition disabled:text-muted-foreground disabled:opacity-40"
                :class="
                    isGekozen(dag.waarde)
                        ? 'bg-primary font-semibold text-primary-foreground'
                        : dag.waarde === vandaagIso
                          ? 'border border-primary/50 font-medium'
                          : 'enabled:hover:bg-secondary'
                "
                @click="wissel(dag.waarde)"
            >
                {{ dag.nummer }}
            </button>
        </div>
    </div>
</template>
