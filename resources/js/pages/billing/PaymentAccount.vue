<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, useForm } from '@inertiajs/vue3';
import { CircleCheck, ExternalLink, FlaskConical, LoaderCircle } from 'lucide-vue-next';
import { ref } from 'vue';

/** De eigen Mollie-rekening van de school koppelen. De sleutel zelf komt nooit terug naar dit scherm. */
const props = defineProps<{
    account: { name: string; live: boolean; since: string } | null;
    directDebits: number;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Online betalen', href: '/instellingen/online-betalen' }];

const wijzigen = ref(props.account === null);
const form = useForm({ key: '', password: '' });
const weg = useForm({ password: '' });
const loskoppelen = ref(false);

const koppel = () =>
    form.put('/instellingen/online-betalen', {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            wijzigen.value = false;
        },
        onError: () => form.reset('password'),
    });

const ontkoppel = () =>
    weg.delete('/instellingen/online-betalen', {
        preserveScroll: true,
        onSuccess: () => {
            loskoppelen.value = false;
            wijzigen.value = true;
        },
        onFinish: () => weg.reset(),
    });

const kaart = 'rounded-xl border border-border bg-card p-5 shadow-sm';
const veld = 'mt-1 h-11 w-full rounded-lg border border-input bg-background px-3 text-base outline-none focus:border-primary';
const stappen = [
    'Log in bij Mollie. Nog geen rekening? Die maak je daar gratis aan.',
    'Zet iDEAL aan bij de betaalmethodes.',
    'Ga in Mollie naar Developers en dan API-sleutels.',
    'Kopieer de Live API-sleutel en plak hem hieronder.',
];
</script>

<template>
    <Head title="Online betalen" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="mx-auto w-full max-w-2xl space-y-4 p-4">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Online betalen</h1>
                <p class="mt-1 text-sm text-muted-foreground">
                    Klanten betalen met iDEAL en het geld komt rechtstreeks op je eigen Mollie-rekening. Wij komen er niet tussen.
                </p>
            </div>

            <section v-if="account" :class="kaart">
                <div class="flex items-start gap-3">
                    <component
                        :is="account.live ? CircleCheck : FlaskConical"
                        class="mt-0.5 size-5 shrink-0"
                        :class="account.live ? 'text-primary' : 'text-warning'"
                    />
                    <div class="min-w-0">
                        <p class="font-medium">Gekoppeld met {{ account.name }}</p>
                        <p class="text-sm text-muted-foreground">
                            Sinds {{ account.since }}.
                            {{
                                account.live
                                    ? 'Klanten kunnen online betalen.'
                                    : 'Dit is een testsleutel: betalingen zijn nagebootst en er komt geen geld binnen.'
                            }}
                        </p>
                    </div>
                </div>
                <div class="mt-3 flex flex-wrap gap-x-5">
                    <button
                        type="button"
                        class="min-h-11 text-sm font-medium text-primary underline underline-offset-4"
                        @click="wijzigen = !wijzigen"
                    >
                        Andere sleutel gebruiken
                    </button>
                    <button
                        type="button"
                        class="min-h-11 text-sm text-muted-foreground underline underline-offset-4"
                        @click="loskoppelen = !loskoppelen"
                    >
                        Loskoppelen
                    </button>
                </div>

                <form v-if="loskoppelen" class="mt-2 border-t border-border pt-4" @submit.prevent="ontkoppel">
                    <p class="text-sm">Klanten kunnen dan niet meer online betalen. Wat al betaald is blijft staan.</p>
                    <label class="mt-3 block text-sm font-medium">
                        Je wachtwoord
                        <input v-model="weg.password" type="password" autocomplete="current-password" :class="veld" />
                    </label>
                    <InputError class="mt-1" :message="weg.errors.password" />
                    <Button type="submit" variant="destructive" class="mt-3 h-11" :disabled="weg.processing">Koppeling weghalen</Button>
                </form>
            </section>

            <form v-if="wijzigen" :class="kaart" @submit.prevent="koppel">
                <p class="font-medium">{{ account ? 'Andere sleutel' : 'Koppel je Mollie-rekening' }}</p>
                <ol class="mt-3 space-y-2 text-sm">
                    <li v-for="(stap, i) in stappen" :key="i" class="flex gap-3">
                        <span class="flex size-6 shrink-0 items-center justify-center rounded-full bg-secondary text-xs font-semibold">{{
                            i + 1
                        }}</span>
                        <span class="pt-0.5">{{ stap }}</span>
                    </li>
                </ol>
                <a
                    href="https://my.mollie.com/dashboard/developers/api-keys"
                    target="_blank"
                    rel="noopener"
                    class="mt-2 inline-flex min-h-11 items-center gap-2 text-sm font-medium text-primary underline underline-offset-4"
                    >Mollie openen <ExternalLink class="size-4"
                /></a>

                <p v-if="directDebits" class="mt-2 rounded-lg border border-warning/30 bg-warning/10 p-3 text-sm">
                    {{ directDebits }} {{ directDebits === 1 ? 'klant betaalt' : 'klanten betalen' }} nu automatisch. Koppel je een andere rekening,
                    dan moeten zij opnieuw toestemming geven.
                </p>

                <label class="mt-3 block text-sm font-medium">
                    API-sleutel
                    <input
                        v-model="form.key"
                        type="text"
                        autocomplete="off"
                        autocapitalize="off"
                        spellcheck="false"
                        placeholder="live_..."
                        :class="veld"
                    />
                </label>
                <InputError class="mt-1" :message="form.errors.key" />

                <label class="mt-3 block text-sm font-medium">
                    Je PlayerPath-wachtwoord
                    <input v-model="form.password" type="password" autocomplete="current-password" :class="veld" />
                </label>
                <InputError class="mt-1" :message="form.errors.password" />
                <p class="mt-1 text-xs text-muted-foreground">Voor de zekerheid: hier bepaal je waar het geld heen gaat.</p>

                <Button type="submit" class="mt-4 h-11" :disabled="form.processing">
                    <LoaderCircle v-if="form.processing" class="mr-2 size-4 animate-spin" />
                    Koppelen
                </Button>
            </form>
        </div>
    </AppLayout>
</template>
