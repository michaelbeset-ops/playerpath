<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, useForm } from '@inertiajs/vue3';
import { LoaderCircle } from 'lucide-vue-next';
import { computed } from 'vue';

/** Wat er op de facturen van de school staat. */
const props = defineProps<{
    settings: {
        enabled: boolean;
        name: string | null;
        address: string | null;
        city: string | null;
        kvk: string | null;
        vat_id: string | null;
        iban: string | null;
        vat_note: string | null;
        prefix: string;
        start_number: number;
    };
    year: number;
    started: boolean;
}>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Facturen', href: '/facturen' },
    { title: 'Instellingen', href: '/facturen/instellingen' },
];

const form = useForm({
    enabled: props.settings.enabled,
    name: props.settings.name ?? '',
    address: props.settings.address ?? '',
    city: props.settings.city ?? '',
    kvk: props.settings.kvk ?? '',
    vat_id: props.settings.vat_id ?? '',
    iban: props.settings.iban ?? '',
    vat_note: props.settings.vat_note ?? '',
    prefix: props.settings.prefix,
    start_number: props.settings.start_number,
});

const voorbeeld = computed(() => form.prefix + props.year + '-' + String(form.start_number || 1).padStart(4, '0'));

const velden = [
    { key: 'name', label: 'Naam op de factuur', hint: '' },
    { key: 'address', label: 'Straat en huisnummer', hint: '' },
    { key: 'city', label: 'Postcode en plaats', hint: '' },
    { key: 'kvk', label: 'KvK-nummer', hint: 'Acht cijfers.' },
    { key: 'vat_id', label: 'Btw-id (optioneel)', hint: 'Zoals NL001234567B01. Verplicht zodra je btw rekent.' },
    { key: 'iban', label: 'Rekeningnummer (optioneel)', hint: 'Voor klanten die zelf overmaken.' },
] as const;
</script>

<template>
    <Head title="Factuurinstellingen" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="mx-auto w-full max-w-2xl p-4">
            <h1 class="text-2xl font-semibold tracking-tight">Je facturen</h1>
            <p class="mt-1 text-sm text-muted-foreground">
                Bij elke betaling komt vanzelf een factuur, op naam van de klant en met een eigen nummer. De klant krijgt hem per e-mail.
            </p>

            <form
                class="mt-6 space-y-5 rounded-xl border border-border bg-card p-5 shadow-sm"
                @submit.prevent="form.post('/facturen/instellingen', { preserveScroll: 'errors' })"
            >
                <label
                    class="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border p-3 text-sm font-medium"
                    :class="form.enabled ? 'border-primary bg-primary/5' : 'border-border'"
                >
                    <input v-model="form.enabled" type="checkbox" class="size-5 accent-primary" />
                    Vanzelf een factuur maken
                </label>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div v-for="v in velden" :key="v.key" class="grid content-start gap-2">
                        <Label :for="v.key">{{ v.label }}</Label>
                        <Input :id="v.key" v-model="form[v.key]" class="h-11" />
                        <p v-if="v.hint" class="text-xs text-muted-foreground">{{ v.hint }}</p>
                        <InputError :message="form.errors[v.key]" />
                    </div>
                </div>

                <div class="grid gap-2">
                    <Label for="vat_note">Toelichting als je geen btw rekent</Label>
                    <Input
                        id="vat_note"
                        v-model="form.vat_note"
                        class="h-11"
                        placeholder="Vrijgesteld van btw op grond van de kleineondernemersregeling"
                    />
                    <p class="text-xs text-muted-foreground">
                        Weet je niet welke regel voor jou geldt? Vraag het je boekhouder; hij komt letterlijk op de factuur.
                    </p>
                    <InputError :message="form.errors.vat_note" />
                </div>

                <div v-if="!started" class="grid gap-4 border-t border-border pt-5 sm:grid-cols-2">
                    <div class="grid content-start gap-2">
                        <Label for="prefix">Voorvoegsel (optioneel)</Label>
                        <Input id="prefix" v-model="form.prefix" class="h-11" />
                        <InputError :message="form.errors.prefix" />
                    </div>
                    <div class="grid content-start gap-2">
                        <Label for="start_number">Eerste nummer van {{ year }}</Label>
                        <Input id="start_number" v-model="form.start_number" type="number" min="1" class="h-11" />
                        <p class="text-xs text-muted-foreground">Heb je dit jaar al facturen gemaakt? Ga dan verder waar je was.</p>
                        <InputError :message="form.errors.start_number" />
                    </div>
                    <p class="text-sm text-muted-foreground sm:col-span-2">
                        Je eerste factuur krijgt nummer <span class="tabular font-medium text-foreground">{{ voorbeeld }}</span
                        >.
                    </p>
                </div>

                <Button type="submit" class="min-h-11" :disabled="form.processing">
                    <LoaderCircle v-if="form.processing" class="mr-2 size-4 animate-spin" />
                    Opslaan
                </Button>
            </form>
        </div>
    </AppLayout>
</template>
