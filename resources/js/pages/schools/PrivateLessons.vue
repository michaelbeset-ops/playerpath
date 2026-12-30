<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { LoaderCircle, Wand2 } from 'lucide-vue-next';

/** Hoe deze school privétraining regelt. Alles staat standaard zoals het altijd werkte. */
const props = defineProps<{
    settings: {
        pay_after: boolean;
        self_booking: boolean;
        guest_requests: boolean;
        weeks_regular: number | null;
        weeks_new: number | null;
        show_phone: boolean;
        trajectories: boolean;
        media_months: number;
    };
    phone: string | null;
    hasPayments: boolean;
    invoicesReady: boolean;
    enrollUrl: string | null;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Privétraining', href: '/instellingen/privetraining' }];

const form = useForm({
    pay_after: props.settings.pay_after,
    self_booking: props.settings.self_booking,
    guest_requests: props.settings.guest_requests,
    weeks_regular: props.settings.weeks_regular ?? ('' as number | ''),
    weeks_new: props.settings.weeks_new ?? ('' as number | ''),
    show_phone: props.settings.show_phone,
    trajectories: props.settings.trajectories,
    media_months: props.settings.media_months,
});

// De werkwijze van een trainer die vooral privétraining geeft, in één tik.
const vulIn = () => {
    form.pay_after = true;
    form.self_booking = false;
    form.guest_requests = true;
    form.weeks_regular = 6;
    form.weeks_new = 2;
    form.show_phone = props.phone !== null;
    form.trajectories = true;
};

const opslaan = () => form.post('/instellingen/privetraining', { preserveScroll: true });

const kaart = 'rounded-xl border border-border bg-card p-5 shadow-sm';
const keuze = 'flex min-h-11 cursor-pointer items-start gap-3 rounded-lg border p-3 text-sm transition';
const actief = (aan: boolean) => (aan ? 'border-primary bg-primary/5' : 'border-border hover:border-primary');
</script>

<template>
    <Head title="Privétraining" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="mx-auto w-full max-w-2xl p-4">
            <h1 class="text-2xl font-semibold tracking-tight">Privétraining</h1>
            <p class="mt-1 text-sm text-muted-foreground">Wie zet de training in de agenda, hoe ver vooruit, en wanneer wordt er betaald?</p>

            <div class="mt-6 rounded-xl border border-primary/30 bg-primary/5 p-4">
                <p class="text-sm font-medium">Geef je vooral privétraining?</p>
                <p class="mt-1 text-sm text-muted-foreground">
                    Dan passen deze keuzes vaak het best: jij plant alles zelf in, de klant betaalt na de training, en een nieuwe klant heeft geen
                    account nodig.
                </p>
                <button
                    type="button"
                    class="mt-3 inline-flex min-h-11 items-center gap-2 rounded-lg border border-primary px-4 text-sm font-medium text-primary"
                    @click="vulIn"
                >
                    <Wand2 class="size-4" />
                    Vul dit voor mij in
                </button>
            </div>

            <form class="mt-4 space-y-4" @submit.prevent="opslaan">
                <fieldset :class="kaart">
                    <legend class="sr-only">Wie zet de training in de agenda?</legend>
                    <p class="font-medium" aria-hidden="true">Wie zet de training in de agenda?</p>
                    <div class="mt-3 grid gap-2">
                        <label :class="[keuze, actief(!form.self_booking)]">
                            <input v-model="form.self_booking" type="radio" :value="false" class="mt-1 size-5 shrink-0 accent-primary" />
                            <span>
                                <span class="block font-medium">Alleen ik</span>
                                <span class="text-muted-foreground">De klant doet een aanvraag. Jij plant hem in of stuurt een ander voorstel.</span>
                            </span>
                        </label>
                        <label :class="[keuze, actief(form.self_booking)]">
                            <input v-model="form.self_booking" type="radio" :value="true" class="mt-1 size-5 shrink-0 accent-primary" />
                            <span>
                                <span class="block font-medium">De klant mag ook zelf boeken</span>
                                <span class="text-muted-foreground">Op de vrije momenten die jij klaarzet. Aanvragen kan ook.</span>
                            </span>
                        </label>
                    </div>
                </fieldset>

                <div :class="kaart">
                    <p class="font-medium">Hoe ver vooruit kan een klant kiezen?</p>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Een vaste klant kan verder vooruit dan een nieuwe. Wie vast is zet je op de pagina van de speler. Leeg is geen grens.
                    </p>
                    <div class="mt-3 grid grid-cols-2 gap-3">
                        <label class="text-sm font-medium">
                            Vaste klanten
                            <span class="mt-1 flex items-center gap-2">
                                <input
                                    v-model="form.weeks_regular"
                                    type="number"
                                    min="1"
                                    max="26"
                                    class="h-11 w-20 rounded-lg border border-input bg-background px-3 text-base outline-none focus:border-primary"
                                />
                                <span class="font-normal text-muted-foreground">weken</span>
                            </span>
                            <InputError :message="form.errors.weeks_regular" />
                        </label>
                        <label class="text-sm font-medium">
                            Nieuwe klanten
                            <span class="mt-1 flex items-center gap-2">
                                <input
                                    v-model="form.weeks_new"
                                    type="number"
                                    min="1"
                                    max="26"
                                    class="h-11 w-20 rounded-lg border border-input bg-background px-3 text-base outline-none focus:border-primary"
                                />
                                <span class="font-normal text-muted-foreground">weken</span>
                            </span>
                            <InputError :message="form.errors.weeks_new" />
                        </label>
                    </div>
                </div>

                <fieldset v-if="hasPayments" :class="kaart">
                    <legend class="sr-only">Wanneer betaalt de klant?</legend>
                    <p class="font-medium" aria-hidden="true">Wanneer betaalt de klant?</p>
                    <div class="mt-3 grid gap-2">
                        <label :class="[keuze, actief(form.pay_after)]">
                            <input v-model="form.pay_after" type="radio" :value="true" class="mt-1 size-5 shrink-0 accent-primary" />
                            <span>
                                <span class="block font-medium">Na de training</span>
                                <span class="text-muted-foreground">Zodra de training is afgelopen gaat het betaalverzoek per e-mail uit.</span>
                            </span>
                        </label>
                        <label :class="[keuze, actief(!form.pay_after)]">
                            <input v-model="form.pay_after" type="radio" :value="false" class="mt-1 size-5 shrink-0 accent-primary" />
                            <span>
                                <span class="block font-medium">Meteen bij het inplannen</span>
                                <span class="text-muted-foreground">Het betaalverzoek gaat mee met de bevestiging.</span>
                            </span>
                        </label>
                    </div>
                    <p class="mt-3 text-sm text-muted-foreground">
                        {{ invoicesReady ? 'Bij elke training komt vanzelf een factuur.' : 'Wil je bij elke training vanzelf een factuur?' }}
                        <Link
                            href="/facturen/instellingen"
                            class="inline-flex min-h-11 items-center font-medium text-primary underline underline-offset-4"
                            >{{ invoicesReady ? 'Factuurgegevens bekijken' : 'Facturen aanzetten' }}</Link
                        >
                    </p>
                </fieldset>

                <div :class="kaart">
                    <p class="font-medium">Zo laagdrempelig mogelijk</p>
                    <div class="mt-3 grid gap-2">
                        <label :class="[keuze, actief(form.guest_requests)]">
                            <input v-model="form.guest_requests" type="checkbox" class="mt-0.5 size-5 shrink-0 accent-primary" />
                            <span>
                                <span class="block font-medium">Aanvragen zonder account</span>
                                <span class="text-muted-foreground">
                                    De klant vult alleen naam, e-mail en telefoon in. Een account maken kan later nog.
                                    <a
                                        v-if="enrollUrl"
                                        :href="enrollUrl"
                                        target="_blank"
                                        class="font-medium text-primary underline underline-offset-4"
                                        >Bekijk de pagina</a
                                    >
                                </span>
                            </span>
                        </label>
                        <label :class="[keuze, actief(form.show_phone)]">
                            <input v-model="form.show_phone" type="checkbox" class="mt-0.5 size-5 shrink-0 accent-primary" />
                            <span>
                                <span class="block font-medium">Belknop voor klanten</span>
                                <span class="text-muted-foreground">
                                    {{
                                        phone
                                            ? 'Op hun beginscherm en op je aanvraagpagina, met ' + phone + '.'
                                            : 'Vul hiervoor eerst je telefoonnummer in bij Inschrijven en betalen, stap Je school.'
                                    }}
                                </span>
                            </span>
                        </label>
                    </div>
                    <InputError class="mt-2" :message="form.errors.show_phone" />
                </div>

                <div :class="kaart">
                    <p class="font-medium">Trajecten</p>
                    <label :class="[keuze, actief(form.trajectories), 'mt-3']">
                        <input v-model="form.trajectories" type="checkbox" class="mt-0.5 size-5 shrink-0 accent-primary" />
                        <span>
                            <span class="block font-medium">Een eigen pagina per klant</span>
                            <span class="text-muted-foreground">
                                Met zijn trainingen en rapporten. De klant kan er een wedstrijdanalyse aanvragen en jij deelt er foto's en video's.
                            </span>
                        </span>
                    </label>
                    <div v-if="form.trajectories" class="mt-4">
                        <p id="bewaren" class="text-sm font-medium">Hoe lang blijven foto's en video's staan?</p>
                        <div class="mt-1 flex flex-wrap gap-2" role="group" aria-labelledby="bewaren">
                            <button
                                v-for="n in [3, 6, 12]"
                                :key="n"
                                type="button"
                                :aria-pressed="form.media_months === n"
                                class="min-h-11 rounded-lg border px-3 text-sm transition"
                                :class="
                                    form.media_months === n
                                        ? 'border-primary bg-primary/10 font-medium text-primary'
                                        : 'border-border hover:border-primary'
                                "
                                @click="form.media_months = n"
                            >
                                {{ n }} maanden
                            </button>
                        </div>
                        <p class="mt-1 text-xs text-muted-foreground">Daarna worden ze vanzelf verwijderd. Geldt voor wat je vanaf nu plaatst.</p>
                    </div>
                </div>

                <Button type="submit" class="min-h-11" :disabled="form.processing">
                    <LoaderCircle v-if="form.processing" class="mr-2 size-4 animate-spin" />
                    Opslaan
                </Button>
            </form>
        </div>
    </AppLayout>
</template>
