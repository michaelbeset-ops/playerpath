<script setup lang="ts">
import CategoryNames, { type Positie } from '@/components/CategoryNames.vue';
import InputError from '@/components/InputError.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import { Button } from '@/components/ui/button';
import PlatformLayout from '@/layouts/PlatformLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowRight, ChevronDown, Info, LoaderCircle, Undo2 } from 'lucide-vue-next';
import { computed, reactive, ref } from 'vue';

/**
 * Een school op maat maken.
 *
 * Een type of een andere school vult het formulier in; er wordt niets
 * opgeslagen voordat je onderaan leest wat er verandert. De vragen komen van
 * de server (SchoolTailoring), dit scherm tekent ze alleen: een vraag erbij
 * is hier geen werk.
 */
type Waarde = string | number | boolean | null | string[];

interface Vraag {
    key: string;
    group: string;
    kind: 'multi' | 'choice' | 'bool' | 'number';
    label: string;
    help?: string | null;
    options?: { value: string; label: string; hint?: string }[];
    only?: { key: string; values: string[] };
    more?: boolean;
    unit?: string;
    min?: number;
    max?: number;
    nullable?: boolean;
}

interface Overname {
    id: number;
    name: string;
    type: string | null;
    answers: Record<string, Waarde>;
    category_names: Record<string, string>;
    category_off: string[];
}

const props = defineProps<{
    school: { id: number; name: string };
    type: string | null;
    types: { value: string; label: string; description: string; answers: Record<string, Waarde> }[];
    questions: Vraag[];
    values: Record<string, Waarde>;
    categoryNames: Positie[];
    categoryMax: number;
    reportCount: number;
    completedOn: string | null;
    others: { id: number; name: string }[];
    copy?: Overname;
}>();

const kopie = <T,>(w: T): T => JSON.parse(JSON.stringify(w));
const beginNamen = Object.fromEntries(props.categoryNames.flatMap((p) => p.categories.map((c) => [c.key, c.name])));

const antwoorden = reactive<Record<string, Waarde>>(kopie(props.values));
const namen = ref<Record<string, string>>({ ...beginNamen });
const beginUit = props.categoryNames.flatMap((p) => p.categories.filter((c) => c.off).map((c) => c.key));
const uit = ref<string[]>([...beginUit]);
const type = ref(props.type);

const vul = (nieuw: Record<string, Waarde>) => {
    for (const [sleutel, waarde] of Object.entries(kopie(nieuw))) {
        if (sleutel in antwoorden) antwoorden[sleutel] = waarde;
    }
};

const kiesType = (waarde: string) => {
    type.value = waarde;
    bron.value = '';
    vul(props.types.find((t) => t.value === waarde)!.answers);
};

const bron = ref<number | ''>('');
const haaltOp = ref(false);

const neemOver = () => {
    if (bron.value === '') return;

    router.reload({
        only: ['copy'],
        data: { van: bron.value },
        onStart: () => (haaltOp.value = true),
        onFinish: () => (haaltOp.value = false),
        onSuccess: () => {
            if (!props.copy) return;
            vul(props.copy.answers);
            type.value = props.copy.type ?? type.value;
            namen.value = Object.fromEntries(Object.keys(beginNamen).map((k) => [k, props.copy!.category_names[k] ?? '']));
            uit.value = [...props.copy.category_off];
        },
    });
};

const terug = () => {
    vul(props.values);
    namen.value = { ...beginNamen };
    uit.value = [...beginUit];
    type.value = props.type;
    bron.value = '';
};

const zichtbaar = (vraag: Vraag) => {
    if (!vraag.only) return true;
    const ander = antwoorden[vraag.only.key];
    return vraag.only.values.some((w) => (Array.isArray(ander) ? ander.includes(w) : ander === w));
};

const groepen = computed(() => {
    const namenVanGroepen = [...new Set(props.questions.map((q) => q.group))];

    return namenVanGroepen
        .map((naam) => {
            const vragen = props.questions.filter((q) => q.group === naam && zichtbaar(q));
            return { naam, hoofd: vragen.filter((q) => !q.more), meer: vragen.filter((q) => q.more) };
        })
        .filter((g) => g.hoofd.length || g.meer.length);
});

const open = reactive<Record<string, boolean>>({});

const wissel = (sleutel: string, waarde: string) => {
    const lijst = antwoorden[sleutel] as string[];
    antwoorden[sleutel] = lijst.includes(waarde) ? lijst.filter((w) => w !== waarde) : [...lijst, waarde];
};

const zetGetal = (vraag: Vraag, invoer: string) => {
    antwoorden[vraag.key] = invoer === '' ? null : Number(invoer);
};

// Volgorde telt niet: aan, uit en weer aan is geen wijziging.
const plat = (w: Waarde) => JSON.stringify(Array.isArray(w) ? [...w].sort() : w);

const tekst = (vraag: Vraag, w: Waarde): string => {
    const label = (v: string) => vraag.options?.find((o) => o.value === v)?.label ?? v;
    if (vraag.kind === 'multi')
        return (
            (vraag.options ?? [])
                .filter((o) => (w as string[]).includes(o.value))
                .map((o) => o.label)
                .join(', ') || 'Niets'
        );
    if (vraag.kind === 'bool') return w ? 'Ja' : 'Nee';
    if (vraag.kind === 'number') return w === null ? (vraag.nullable ? 'Geen grens' : 'Leeg') : w + ' ' + vraag.unit;
    return label(String(w));
};

// Wat niet in beeld is verandert ook niet: je slaat alleen op wat je ziet.
const gewijzigd = computed(() => props.questions.filter((q) => zichtbaar(q) && plat(antwoorden[q.key]) !== plat(props.values[q.key])));
const wijzigingen = computed(() =>
    gewijzigd.value.map((q) => ({ key: q.key, label: q.label, van: tekst(q, props.values[q.key]), naar: tekst(q, antwoorden[q.key]) })),
);

const metKaart = computed(() => antwoorden.card !== 'none');
const standaardNaam = Object.fromEntries(props.categoryNames.flatMap((p) => p.categories.map((c) => [c.key, c.default])));
const andereNamen = computed(() => Object.keys(beginNamen).filter((k) => (namen.value[k] ?? '').trim() !== beginNamen[k]));
const andersAan = computed(() => Object.keys(beginNamen).filter((k) => uit.value.includes(k) !== beginUit.includes(k)));
const ietsTeDoen = computed(() => gewijzigd.value.length > 0 || andereNamen.value.length > 0 || andersAan.value.length > 0 || type.value !== props.type);
const aantal = computed(() => wijzigingen.value.length + andereNamen.value.length + andersAan.value.length);

const form = useForm({});
const fouten = computed(() => form.errors as Record<string, string | undefined>);
const fout = (sleutel: string) => fouten.value['answers.' + sleutel] ?? fouten.value['answers.' + sleutel + '.0'];

const opslaan = () =>
    form
        // Alleen wat je wijzigde. Wat de eigenaar intussen zelf aanpaste blijft
        // zo staan.
        .transform(() => ({
            type: type.value,
            answers: Object.fromEntries(gewijzigd.value.map((q) => [q.key, antwoorden[q.key]])),
            ...(andereNamen.value.length || andersAan.value.length ? { category_names: namen.value, category_off: uit.value } : {}),
        }))
        .patch('/beheer/scholen/' + props.school.id + '/op-maat', {
            preserveScroll: true,
            // Een fout achter "Meer instellingen" moet je kunnen zien.
            onError: () => props.questions.forEach((q) => fout(q.key) && q.more && (open[q.group] = true)),
        });

const kaart = 'rounded-xl border border-border bg-card p-5 shadow-sm';
const keuze = 'flex min-h-11 cursor-pointer items-start gap-3 rounded-lg border p-3 text-sm transition';
const actief = (aan: boolean) => (aan ? 'border-primary bg-primary/5' : 'border-border hover:border-primary/40');
</script>

<template>
    <Head :title="school.name + ' op maat'" />

    <PlatformLayout>
        <div class="mx-auto max-w-3xl pb-8">
            <Link
                :href="'/beheer/scholen/' + school.id"
                class="inline-flex min-h-11 items-center text-sm text-muted-foreground underline underline-offset-4"
                >Terug naar {{ school.name }}</Link
            >

            <h1 class="mt-2 text-2xl font-semibold tracking-tight">{{ school.name }} op maat</h1>
            <p class="mt-1 text-sm text-muted-foreground">Kies wat het meest lijkt en pas aan wat anders is. Onderaan zie je wat er verandert.</p>

            <p v-if="completedOn" class="mt-4 flex gap-3 rounded-xl border border-warning/30 bg-warning/10 p-4 text-sm">
                <Info class="mt-0.5 size-4 shrink-0 text-warning" />
                <span>Deze school draait al: de eigenaar heeft alles ingesteld op {{ completedOn }}. Wat je hier wijzigt, geldt meteen.</span>
            </p>

            <form class="mt-4 space-y-4" @submit.prevent="opslaan">
                <!-- 1. Beginnen vanuit een type of een andere school -->
                <fieldset :class="kaart">
                    <legend class="sr-only">Wat voor school is het?</legend>
                    <p class="font-medium" aria-hidden="true">Wat voor school is het?</p>
                    <p class="mt-1 text-sm text-muted-foreground">Dit vult de vragen hieronder in. Er wordt nog niets opgeslagen.</p>

                    <div class="mt-3 grid gap-2 sm:grid-cols-2">
                        <button
                            v-for="t in types"
                            :key="t.value"
                            type="button"
                            :class="[keuze, 'flex-col !gap-0.5 text-left', actief(type === t.value)]"
                            :aria-pressed="type === t.value"
                            @click="kiesType(t.value)"
                        >
                            <span class="font-medium">{{ t.label }}</span>
                            <span class="text-xs text-muted-foreground">{{ t.description }}</span>
                        </button>
                    </div>

                    <label v-if="others.length" class="mt-4 block text-sm font-medium">
                        Of neem een andere school over
                        <span class="mt-1 flex items-center gap-2">
                            <select
                                v-model="bron"
                                class="h-11 w-full min-w-0 rounded-lg border border-input bg-background px-3 text-base font-normal outline-none focus:border-primary sm:text-sm"
                                @change="neemOver"
                            >
                                <option value="">Kies een school</option>
                                <option v-for="s in others" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </select>
                            <LoaderCircle v-if="haaltOp" class="size-4 shrink-0 animate-spin text-muted-foreground" />
                        </span>
                        <span class="mt-1 block text-xs font-normal text-muted-foreground">Alleen de instellingen, nooit klanten of prijzen.</span>
                    </label>
                    <InputError class="mt-2" :message="fouten.type" />
                </fieldset>

                <!-- 2. De vragen, per onderwerp -->
                <section v-for="groep in groepen" :key="groep.naam" :class="kaart">
                    <h2 class="font-medium">{{ groep.naam }}</h2>

                    <template v-for="(deel, i) in [groep.hoofd, groep.meer]" :key="i">
                        <button
                            v-if="i === 1 && deel.length"
                            type="button"
                            class="mt-3 inline-flex min-h-11 items-center gap-2 text-sm font-medium text-primary"
                            :aria-expanded="!!open[groep.naam]"
                            @click="open[groep.naam] = !open[groep.naam]"
                        >
                            <ChevronDown class="size-4 transition" :class="open[groep.naam] ? 'rotate-180' : ''" />
                            {{ open[groep.naam] ? 'Minder instellingen' : 'Meer instellingen' }}
                        </button>

                        <div v-if="deel.length && (i === 0 || open[groep.naam])" class="mt-3 space-y-5">
                            <div v-for="vraag in deel" :key="vraag.key">
                                <ToggleSwitch
                                    v-if="vraag.kind === 'bool'"
                                    :model-value="antwoorden[vraag.key] as boolean"
                                    :label="vraag.label"
                                    :description="vraag.help ?? undefined"
                                    @update:model-value="antwoorden[vraag.key] = $event"
                                />

                                <label v-else-if="vraag.kind === 'number'" class="block text-sm font-medium">
                                    {{ vraag.label }}
                                    <span class="mt-1 flex items-center gap-2">
                                        <input
                                            type="number"
                                            inputmode="numeric"
                                            :min="vraag.min"
                                            :max="vraag.max"
                                            :value="antwoorden[vraag.key] ?? ''"
                                            class="h-11 w-20 rounded-lg border border-input bg-background px-3 text-base outline-none focus:border-primary"
                                            @input="zetGetal(vraag, ($event.target as HTMLInputElement).value)"
                                        />
                                        <span class="font-normal text-muted-foreground">{{ vraag.unit }}</span>
                                    </span>
                                    <span v-if="vraag.help" class="mt-1 block text-xs font-normal text-muted-foreground">{{ vraag.help }}</span>
                                </label>

                                <fieldset v-else class="min-w-0">
                                    <legend class="text-sm font-medium">{{ vraag.label }}</legend>
                                    <p v-if="vraag.help" class="text-xs text-muted-foreground">{{ vraag.help }}</p>
                                    <div class="mt-2 grid gap-2 sm:grid-cols-2">
                                        <label
                                            v-for="optie in vraag.options"
                                            :key="optie.value"
                                            :class="[
                                                keuze,
                                                actief(
                                                    vraag.kind === 'multi'
                                                        ? (antwoorden[vraag.key] as string[]).includes(optie.value)
                                                        : antwoorden[vraag.key] === optie.value,
                                                ),
                                            ]"
                                        >
                                            <input
                                                v-if="vraag.kind === 'multi'"
                                                type="checkbox"
                                                :checked="(antwoorden[vraag.key] as string[]).includes(optie.value)"
                                                class="mt-0.5 size-5 shrink-0 accent-primary"
                                                @change="wissel(vraag.key, optie.value)"
                                            />
                                            <input
                                                v-else
                                                v-model="antwoorden[vraag.key]"
                                                type="radio"
                                                :name="vraag.key"
                                                :value="optie.value"
                                                class="mt-0.5 size-5 shrink-0 accent-primary"
                                            />
                                            <span class="min-w-0">
                                                <span class="block font-medium">{{ optie.label }}</span>
                                                <span v-if="optie.hint" class="block text-xs text-muted-foreground">{{ optie.hint }}</span>
                                            </span>
                                        </label>
                                    </div>
                                </fieldset>
                                <InputError class="mt-1" :message="fout(vraag.key)" />
                            </div>
                        </div>
                    </template>

                    <!-- Eigen namen horen bij de spelerskaart. -->
                    <template v-if="groep.naam === 'Spelerskaart' && metKaart">
                        <button
                            type="button"
                            class="mt-3 inline-flex min-h-11 items-center gap-2 text-left text-sm font-medium text-primary"
                            :aria-expanded="!!open.namen"
                            @click="open.namen = !open.namen"
                        >
                            <ChevronDown class="size-4 shrink-0 transition" :class="open.namen ? 'rotate-180' : ''" />
                            Waar de school op beoordeelt
                        </button>
                        <CategoryNames
                            v-if="open.namen"
                            v-model="namen"
                            v-model:off="uit"
                            class="mt-2"
                            :positions="categoryNames"
                            :max="categoryMax"
                            :report-count="reportCount"
                            :errors="fouten"
                        />
                    </template>
                </section>

                <!-- 3. Wat er verandert, en dan pas opslaan -->
                <section :class="kaart" aria-live="polite">
                    <h2 class="font-medium">Dit verandert er</h2>

                    <p v-if="!aantal" class="mt-1 text-sm text-muted-foreground">
                        {{ ietsTeDoen ? 'De instellingen blijven gelijk; alleen het type wordt bewaard.' : 'Nog niets.' }}
                    </p>
                    <ul v-else class="mt-2 divide-y divide-border text-sm">
                        <li v-for="w in wijzigingen" :key="w.key" class="py-2">
                            <span class="block text-xs text-muted-foreground">{{ w.label }}</span>
                            <span class="mt-0.5 block text-muted-foreground line-through">{{ w.van }}</span>
                            <span class="flex items-start gap-1.5 font-medium">
                                <ArrowRight class="mt-0.5 size-4 shrink-0 text-primary" />{{ w.naar }}
                            </span>
                        </li>
                        <li v-for="k in andereNamen" :key="k" class="py-2">
                            <span class="block text-xs text-muted-foreground">Naam van een onderdeel</span>
                            <span class="mt-0.5 block text-muted-foreground line-through">{{ beginNamen[k] || standaardNaam[k] }}</span>
                            <span class="flex items-start gap-1.5 font-medium">
                                <ArrowRight class="mt-0.5 size-4 shrink-0 text-primary" />{{ namen[k]?.trim() || standaardNaam[k] }}
                            </span>
                        </li>
                        <li v-for="k in andersAan" :key="'aan-' + k" class="py-2">
                            <span class="block text-xs text-muted-foreground">Onderdeel in het rapport</span>
                            <span class="flex items-start gap-1.5 font-medium">
                                <ArrowRight class="mt-0.5 size-4 shrink-0 text-primary" />{{ namen[k]?.trim() || standaardNaam[k] }}
                                {{ uit.includes(k) ? 'uit' : 'aan' }}
                            </span>
                        </li>
                    </ul>
                </section>

                <div
                    class="sticky bottom-0 z-10 -mx-4 flex items-center gap-2 border-t border-border bg-background/95 px-4 py-3 backdrop-blur sm:mx-0 sm:rounded-xl sm:border sm:bg-card"
                >
                    <Button type="submit" class="h-11" :disabled="form.processing || !ietsTeDoen">
                        <LoaderCircle v-if="form.processing" class="mr-2 size-4 animate-spin" />
                        Opslaan
                    </Button>
                    <button
                        v-if="ietsTeDoen"
                        type="button"
                        class="inline-flex min-h-11 items-center gap-2 px-2 text-sm text-muted-foreground"
                        @click="terug"
                    >
                        <Undo2 class="size-4" />
                        Ongedaan maken
                    </button>
                    <span class="ml-auto text-right text-xs text-muted-foreground">
                        {{ aantal === 0 ? 'Niets gewijzigd' : aantal === 1 ? '1 wijziging' : aantal + ' wijzigingen' }}
                    </span>
                </div>
            </form>
        </div>
    </PlatformLayout>
</template>
