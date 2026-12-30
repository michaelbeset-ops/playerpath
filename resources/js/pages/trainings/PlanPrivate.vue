<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { eindtijdSchuiftMee } from '@/lib/tijd';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { CalendarPlus, LoaderCircle, Search, Star, UserPlus, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

/**
 * De eigenaar zet zelf een privétraining in de agenda. Drie vragen, in de
 * volgorde waarin je ze aan de telefoon stelt: voor wie, wanneer, en wat.
 */
const props = defineProps<{
    products: { id: number; name: string; amount: string; is_free: boolean; location_id: number | null }[];
    players: { id: number; name: string; guardian: string | null; is_regular: boolean; trajectory: { id: number; name: string } | null }[];
    trainers: { id: number; name: string }[];
    locations: { id: number; name: string }[];
    positions: Record<string, string>;
    payAfter: boolean;
    useTrajectories: boolean;
    preset: {
        player_id: number | null;
        product_id: number | null;
        date: string | null;
        starts_at: string | null;
        ends_at: string | null;
        user_id: number | null;
        location_id: number | null;
    };
    agenda: { date: string; items: { id: number; label: string; player: string | null; time: string; trainers: string }[] } | null;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Trainingen', href: '/trainings' },
    { title: 'Privétraining inplannen', href: '/privetraining/inplannen' },
];

const eerste = props.products.find((p) => p.id === props.preset.product_id) ?? props.products[0];
const bestaat = (lijst: { id: number }[], id: number | null | undefined) => (id != null && lijst.some((x) => x.id === id) ? id : null);

const form = useForm({
    player_id: bestaat(props.players, props.preset.player_id),
    guardian_name: '',
    guardian_email: '',
    first_name: '',
    last_name: '',
    date_of_birth: '',
    position: Object.keys(props.positions)[0] ?? '',
    is_regular: false,
    product_id: eerste?.id ?? null,
    date: props.preset.date ?? '',
    starts_at: props.preset.starts_at ?? '16:00',
    ends_at: props.preset.ends_at ?? '17:00',
    weeks: 1,
    trajectory: 'none' as 'none' | 'current' | 'new',
    trajectory_name: '',
    trajectory_goal: '',
    user_id: bestaat(props.trainers, props.preset.user_id) ?? (props.trainers.length === 1 ? props.trainers[0].id : null),
    location_id: bestaat(props.locations, props.preset.location_id ?? eerste?.location_id),
});

eindtijdSchuiftMee(form);

// Zonder klanten valt er niets te kiezen: dan meteen het formulier voor een nieuwe.
const nieuw = ref(props.players.length === 0);
const zoek = ref('');
const gekozen = computed(() => props.players.find((p) => p.id === form.player_id) ?? null);
const aanbod = computed(() => props.products.find((p) => p.id === form.product_id) ?? null);

// Vaste klanten staan vooraan; die plan je het vaakst in.
const gevonden = computed(() => {
    const term = zoek.value.trim().toLowerCase();
    return props.players
        .filter((p) => term === '' || (p.name + ' ' + (p.guardian ?? '')).toLowerCase().includes(term))
        .sort((a, b) => Number(b.is_regular) - Number(a.is_regular))
        .slice(0, 6);
});

// Het traject volgt je keuzes: loopt er een, dan hoort de training daar meestal
// bij; plan je een reeks, dan is dat meestal een nieuw traject.
const lopend = computed(() => gekozen.value?.trajectory ?? null);
const naamAangeraakt = ref(false);
watch(
    [lopend, () => Number(form.weeks)],
    ([traject, weken]) => {
        if (!props.useTrajectories) return;
        form.trajectory = traject ? 'current' : weken > 1 ? 'new' : 'none';
        if (!naamAangeraakt.value) form.trajectory_name = weken > 1 ? `Traject van ${weken} weken` : 'Nieuw traject';
    },
    { immediate: true },
);
const trajectKeuzes = computed(() => [
    ...(lopend.value ? [{ waarde: 'current' as const, label: 'Bij ' + lopend.value.name }] : []),
    { waarde: 'new' as const, label: 'Nieuw traject' },
    { waarde: 'none' as const, label: 'Losse training' },
]);

const naarNieuw = () => {
    nieuw.value = true;
    form.player_id = null;
};

// Wat er die dag al staat, zonder het formulier kwijt te raken.
watch(
    () => form.date,
    (datum) => {
        if (/^20\d{2}-\d{2}-\d{2}$/.test(datum)) {
            router.reload({ only: ['agenda'], data: { datum } });
        }
    },
);

const dagNaam = computed(() =>
    form.date ? new Date(form.date + 'T00:00:00').toLocaleDateString('nl-NL', { weekday: 'long', day: 'numeric', month: 'long' }) : '',
);

const plan = () => form.post('/privetraining/inplannen', { preserveScroll: 'errors' });

const veld = 'mt-1 h-11 w-full min-w-0 rounded-lg border border-input bg-background px-3 text-base outline-none focus:border-primary sm:text-sm';
const kaart = 'rounded-xl border border-border bg-card p-4 shadow-sm sm:p-5';
</script>

<template>
    <Head title="Privétraining inplannen" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="mx-auto w-full max-w-2xl p-4">
            <h1 class="text-2xl font-semibold tracking-tight">Privétraining inplannen</h1>
            <p class="mt-1 text-sm text-muted-foreground">Kies een klant en een moment. De training staat meteen in de agenda.</p>

            <div v-if="!products.length" class="mt-6 rounded-xl border border-dashed border-border bg-card/50 p-6 text-center text-sm">
                <p class="font-medium">Er is nog geen privétraining in je aanbod</p>
                <p class="mt-1 text-muted-foreground">Zet er eerst een neer, met een prijs. Daarna plan je hem hier in.</p>
                <Link href="/aanbod/create" class="mt-3 inline-flex min-h-11 items-center font-medium text-primary underline underline-offset-4">
                    Aanbod toevoegen
                </Link>
            </div>

            <form v-else class="mt-6 space-y-4" @submit.prevent="plan">
                <section :class="kaart">
                    <h2 class="font-medium">Voor wie?</h2>

                    <div v-if="gekozen" class="mt-3 flex items-center gap-3 rounded-lg border border-primary bg-primary/5 p-3">
                        <div class="min-w-0 flex-1">
                            <p class="font-medium">{{ gekozen.name }}</p>
                            <p class="text-xs text-muted-foreground">
                                {{ gekozen.guardian ?? 'Nog geen ouder gekoppeld: er gaat geen bericht uit'
                                }}<template v-if="gekozen.is_regular"> · vaste klant</template>
                            </p>
                        </div>
                        <button
                            type="button"
                            class="flex size-11 shrink-0 items-center justify-center rounded-lg text-muted-foreground hover:text-foreground"
                            aria-label="Andere klant kiezen"
                            @click="form.player_id = null"
                        >
                            <X class="size-4" />
                        </button>
                    </div>

                    <template v-else-if="!nieuw">
                        <div class="relative mt-3">
                            <Search class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                            <input
                                v-model="zoek"
                                type="search"
                                aria-label="Zoek een klant"
                                placeholder="Zoek op speler of ouder"
                                class="h-11 w-full rounded-lg border border-input bg-background pl-9 pr-3 text-base outline-none focus:border-primary sm:text-sm"
                            />
                        </div>
                        <div class="mt-2 divide-y divide-border rounded-lg border border-border">
                            <button
                                v-for="p in gevonden"
                                :key="p.id"
                                type="button"
                                class="flex min-h-11 w-full items-center gap-2 px-3 py-2 text-left text-sm transition hover:bg-secondary"
                                @click="form.player_id = p.id"
                            >
                                <span class="min-w-0 flex-1">
                                    <span class="font-medium">{{ p.name }}</span>
                                    <span v-if="p.guardian" class="block text-xs text-muted-foreground">{{ p.guardian }}</span>
                                </span>
                                <Star v-if="p.is_regular" class="size-4 shrink-0 text-primary" aria-label="Vaste klant" />
                            </button>
                            <p v-if="!gevonden.length" class="p-3 text-sm text-muted-foreground">Niemand gevonden.</p>
                        </div>
                        <button
                            type="button"
                            class="mt-2 inline-flex min-h-11 items-center gap-2 text-sm font-medium text-primary underline underline-offset-4"
                            @click="naarNieuw"
                        >
                            <UserPlus class="size-4" />
                            Nieuwe klant
                        </button>
                    </template>

                    <div v-else class="mt-3 grid gap-3">
                        <p class="text-sm text-muted-foreground">
                            De klant hoeft geen account te maken. Hij krijgt de afspraak en het betaalverzoek per e-mail.
                        </p>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div>
                                <label for="guardian_name" class="text-sm font-medium">Naam van de ouder</label>
                                <input id="guardian_name" v-model="form.guardian_name" :class="veld" />
                                <InputError :message="form.errors.guardian_name" />
                            </div>
                            <div>
                                <label for="guardian_email" class="text-sm font-medium">E-mailadres</label>
                                <input id="guardian_email" v-model="form.guardian_email" type="email" :class="veld" />
                                <InputError :message="form.errors.guardian_email" />
                            </div>
                            <div>
                                <label for="first_name" class="text-sm font-medium">Voornaam speler</label>
                                <input id="first_name" v-model="form.first_name" :class="veld" />
                                <InputError :message="form.errors.first_name" />
                            </div>
                            <div>
                                <label for="last_name" class="text-sm font-medium">Achternaam speler</label>
                                <input id="last_name" v-model="form.last_name" :class="veld" />
                                <InputError :message="form.errors.last_name" />
                            </div>
                            <div>
                                <label for="date_of_birth" class="text-sm font-medium">Geboortedatum</label>
                                <input id="date_of_birth" v-model="form.date_of_birth" type="date" :class="veld" />
                                <InputError :message="form.errors.date_of_birth" />
                            </div>
                            <div>
                                <label for="position" class="text-sm font-medium">Positie</label>
                                <select id="position" v-model="form.position" :class="veld">
                                    <option v-for="(label, waarde) in positions" :key="waarde" :value="waarde">{{ label }}</option>
                                </select>
                                <InputError :message="form.errors.position" />
                            </div>
                        </div>
                        <label class="flex min-h-11 cursor-pointer items-center gap-3 text-sm">
                            <input v-model="form.is_regular" type="checkbox" class="size-5 accent-primary" />
                            Dit wordt een vaste klant
                        </label>
                        <button
                            v-if="players.length"
                            type="button"
                            class="inline-flex min-h-11 items-center justify-self-start text-sm text-muted-foreground underline underline-offset-4"
                            @click="nieuw = false"
                        >
                            Toch een bestaande klant kiezen
                        </button>
                    </div>
                    <InputError :message="form.errors.player_id" />
                </section>

                <section :class="kaart">
                    <h2 class="font-medium">Wanneer?</h2>
                    <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3">
                        <div class="col-span-2 sm:col-span-1">
                            <label for="date" class="text-sm font-medium">Datum</label>
                            <input id="date" v-model="form.date" type="date" required :class="veld" />
                            <InputError :message="form.errors.date" />
                        </div>
                        <div>
                            <label for="starts_at" class="text-sm font-medium">Van</label>
                            <input id="starts_at" v-model="form.starts_at" type="time" required :class="veld" />
                            <InputError :message="form.errors.starts_at" />
                        </div>
                        <div>
                            <label for="ends_at" class="text-sm font-medium">Tot</label>
                            <input id="ends_at" v-model="form.ends_at" type="time" required :class="veld" />
                            <InputError :message="form.errors.ends_at" />
                        </div>
                    </div>

                    <div v-if="agenda && agenda.date === form.date" class="mt-3 rounded-lg bg-secondary px-3 py-2 text-sm" aria-live="polite">
                        <p v-if="!agenda.items.length" class="text-muted-foreground">
                            <span class="inline-block first-letter:uppercase">{{ dagNaam }}</span> is nog leeg.
                        </p>
                        <template v-else>
                            <p class="font-medium">Dit staat er al op {{ dagNaam }}</p>
                            <p v-for="item in agenda.items" :key="item.id" class="tabular mt-1 text-muted-foreground">
                                {{ item.time }} · {{ item.player ?? item.label }}<template v-if="item.trainers"> · {{ item.trainers }}</template>
                            </p>
                        </template>
                    </div>

                    <div class="mt-4">
                        <p id="weken" class="text-sm font-medium">Hoeveel weken achter elkaar?</p>
                        <div class="mt-1 flex flex-wrap gap-2" role="group" aria-labelledby="weken">
                            <button
                                v-for="n in [1, 4, 6, 10]"
                                :key="n"
                                type="button"
                                :aria-pressed="Number(form.weeks) === n"
                                class="min-h-11 rounded-lg border px-3 text-sm transition"
                                :class="
                                    Number(form.weeks) === n
                                        ? 'border-primary bg-primary/10 font-medium text-primary'
                                        : 'border-border hover:border-primary'
                                "
                                @click="form.weeks = n"
                            >
                                {{ n === 1 ? 'Alleen deze keer' : n + ' weken' }}
                            </button>
                            <input
                                v-model.number="form.weeks"
                                type="number"
                                min="1"
                                max="26"
                                aria-label="Ander aantal weken"
                                class="h-11 w-20 rounded-lg border border-input bg-background px-3 text-base outline-none focus:border-primary sm:text-sm"
                            />
                        </div>
                        <p v-if="Number(form.weeks) > 1" class="mt-1 text-xs text-muted-foreground">
                            Elke week op dezelfde dag en tijd. Elke training kun je daarna los verzetten of afzeggen.
                        </p>
                        <InputError :message="form.errors.weeks" />
                    </div>
                </section>

                <section v-if="useTrajectories" :class="kaart">
                    <h2 id="traject" class="font-medium">Hoort dit bij een traject?</h2>
                    <div class="mt-3 flex flex-wrap gap-2" role="group" aria-labelledby="traject">
                        <button
                            v-for="k in trajectKeuzes"
                            :key="k.waarde"
                            type="button"
                            :aria-pressed="form.trajectory === k.waarde"
                            class="min-h-11 rounded-lg border px-3 text-left text-sm transition"
                            :class="
                                form.trajectory === k.waarde
                                    ? 'border-primary bg-primary/10 font-medium text-primary'
                                    : 'border-border hover:border-primary'
                            "
                            @click="form.trajectory = k.waarde"
                        >
                            {{ k.label }}
                        </button>
                    </div>
                    <div v-if="form.trajectory === 'new'" class="mt-3 grid gap-3">
                        <label class="text-sm font-medium">
                            Naam
                            <input v-model="form.trajectory_name" type="text" maxlength="80" :class="veld" @input="naamAangeraakt = true" />
                            <InputError :message="form.errors.trajectory_name" />
                        </label>
                        <label class="text-sm font-medium">
                            Waar werken jullie naartoe? <span class="font-normal text-muted-foreground">(mag leeg)</span>
                            <input v-model="form.trajectory_goal" type="text" maxlength="1000" :class="veld" />
                            <InputError :message="form.errors.trajectory_goal" />
                        </label>
                    </div>
                </section>

                <section :class="kaart">
                    <h2 class="font-medium">Wat en waar?</h2>
                    <div class="mt-3 grid gap-3 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <label for="product_id" class="text-sm font-medium">Training</label>
                            <select id="product_id" v-model="form.product_id" :class="veld">
                                <option v-for="p in products" :key="p.id" :value="p.id">{{ p.name }} · {{ p.is_free ? 'gratis' : p.amount }}</option>
                            </select>
                            <InputError :message="form.errors.product_id" />
                        </div>
                        <div>
                            <label for="user_id" class="text-sm font-medium">Trainer</label>
                            <select id="user_id" v-model="form.user_id" :class="veld">
                                <option :value="null">Nog niet bekend</option>
                                <option v-for="t in trainers" :key="t.id" :value="t.id">{{ t.name }}</option>
                            </select>
                            <InputError :message="form.errors.user_id" />
                        </div>
                        <div>
                            <label for="location_id" class="text-sm font-medium">Locatie</label>
                            <select id="location_id" v-model="form.location_id" :class="veld">
                                <option :value="null">Zoals bij het aanbod</option>
                                <option v-for="l in locations" :key="l.id" :value="l.id">{{ l.name }}</option>
                            </select>
                            <InputError :message="form.errors.location_id" />
                        </div>
                    </div>
                    <p v-if="aanbod && !aanbod.is_free" class="mt-3 text-sm text-muted-foreground">
                        {{
                            payAfter
                                ? 'De klant krijgt na elke training een betaalverzoek van ' + aanbod.amount + '.'
                                : 'De klant krijgt een rekening van ' + aanbod.amount + ' per training.'
                        }}
                    </p>
                </section>

                <Button type="submit" class="min-h-11 w-full sm:w-auto" :disabled="form.processing || (!nieuw && !form.player_id)">
                    <LoaderCircle v-if="form.processing" class="mr-2 size-4 animate-spin" />
                    <CalendarPlus v-else class="mr-2 size-4" />
                    {{ Number(form.weeks) > 1 ? form.weeks + ' trainingen in de agenda zetten' : 'In de agenda zetten' }}
                </Button>
            </form>
        </div>
    </AppLayout>
</template>
