<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import PlatformLayout from '@/layouts/PlatformLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps<{
    school: {
        id: number;
        name: string;
        slug: string;
        brand_color: string | null;
        contact_name: string | null;
        contact_email: string | null;
        contact_phone: string | null;
        notes: string | null;
        package: string | null;
        addons: Record<string, number>;
    } | null;
    packages: { value: string; label: string; description: string; price: string; priceCents: number; features: string[] }[];
    addons: {
        value: string;
        label: string;
        description: string;
        price: string;
        priceCents: number;
        perUnit: boolean;
        feature: string | null;
    }[];
    domain: string | null;
    types?: { value: string; label: string; description: string; summary: { key: string; label: string; value: string }[] }[];
}>();

const bewerken = computed(() => props.school !== null);

const form = useForm({
    name: props.school?.name ?? '',
    slug: props.school?.slug ?? '',
    brand_color: props.school?.brand_color ?? '',
    contact_name: props.school?.contact_name ?? '',
    contact_email: props.school?.contact_email ?? '',
    contact_phone: props.school?.contact_phone ?? '',
    notes: props.school?.notes ?? '',
    package: props.school?.package ?? '',
    // Aan/uit als true/false, vestigingen als aantal.
    addons: Object.fromEntries(
        props.addons.map((a) => {
            const huidig = props.school?.addons?.[a.value] ?? 0;
            return [a.value, a.perUnit ? huidig : huidig > 0];
        }),
    ) as Record<string, boolean | number>,
    school_type: '',
    owner_name: '',
    owner_email: '',
});

// Het adres volgt de naam zolang je hem niet zelf hebt aangepast. Bij een
// bestaande school niet: die slug is het subdomein en mag niet zomaar
// verschuiven onder de voeten van een school die al draait.
const slugAangeraakt = ref(props.school !== null);

function slugVan(waarde: string): string {
    return waarde
        .toLowerCase()
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
}

// Wat de school per maand kost, zoals de server het ook optelt.
const totaal = computed(() => {
    const basis = props.packages.find((p) => p.value === form.package);
    if (!basis) {
        return null;
    }
    const basisCents = basis.priceCents;
    const extra = props.addons.reduce((som, a) => som + a.priceCents * Number(form.addons[a.value] ?? 0), 0);
    return new Intl.NumberFormat('nl-NL', { style: 'currency', currency: 'EUR' }).format((basisCents + extra) / 100);
});

const gekozenType = computed(() => props.types?.find((t) => t.value === form.school_type) ?? null);

const naamGewijzigd = () => {
    if (!bewerken.value && !slugAangeraakt.value) {
        form.slug = slugVan(form.name);
    }
};

const opslaan = () => (bewerken.value ? form.patch('/beheer/scholen/' + props.school!.id) : form.post('/beheer/scholen'));
</script>

<template>
    <Head :title="bewerken ? 'School bewerken' : 'Nieuwe school'" />

    <PlatformLayout>
        <Link href="/beheer/scholen" class="inline-flex min-h-11 items-center text-sm text-muted-foreground underline underline-offset-4"
            >Terug naar scholen</Link
        >

        <h1 class="mt-2 text-2xl font-semibold tracking-tight">
            {{ bewerken ? school!.name + ' bewerken' : 'Nieuwe school' }}
        </h1>

        <form class="mt-4 space-y-4" @submit.prevent="opslaan">
            <div class="rounded-xl border border-border bg-card p-5 shadow-sm">
                <p class="font-medium">De school</p>

                <div class="mt-4 grid gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="name">Naam</Label>
                        <Input id="name" v-model="form.name" required placeholder="Keepersschool Rob" @input="naamGewijzigd" />
                        <InputError :message="form.errors.name" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="slug">Adres</Label>
                        <Input id="slug" v-model="form.slug" required placeholder="keepersschool-rob" @input="slugAangeraakt = true" />
                        <p class="text-xs text-muted-foreground">
                            <template v-if="domain"
                                >Wordt <span class="font-medium text-foreground">{{ form.slug || '…' }}.{{ domain }}</span></template
                            >
                            <template v-else>Alleen kleine letters, cijfers en streepjes. Dit wordt later het subdomein.</template>
                        </p>
                        <InputError :message="form.errors.slug" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="brand_color">Merkkleur <span class="text-muted-foreground">(optioneel)</span></Label>
                        <div class="flex items-center gap-2">
                            <input
                                type="color"
                                :value="/^#[0-9a-fA-F]{6}$/.test(form.brand_color) ? form.brand_color : '#12813D'"
                                class="size-10 shrink-0 cursor-pointer rounded-lg border border-input bg-background"
                                aria-label="Kies een merkkleur"
                                @input="form.brand_color = ($event.target as HTMLInputElement).value"
                            />
                            <Input id="brand_color" v-model="form.brand_color" placeholder="#12813D" />
                        </div>
                        <InputError :message="form.errors.brand_color" />
                    </div>
                </div>
            </div>

            <fieldset v-if="!bewerken && types" class="rounded-xl border border-border bg-card p-5 shadow-sm">
                <legend class="sr-only">Wat voor school is het?</legend>
                <p class="font-medium" aria-hidden="true">Wat voor school is het?</p>
                <p class="mt-1 text-sm text-muted-foreground">De app staat dan meteen goed. Aanpassen kan straks bij Op maat.</p>

                <div class="mt-4 grid gap-2 sm:grid-cols-2">
                    <label
                        v-for="type in types"
                        :key="type.value"
                        class="flex min-h-11 cursor-pointer items-start gap-3 rounded-lg border p-3 text-sm transition"
                        :class="form.school_type === type.value ? 'border-primary bg-primary/5' : 'border-border hover:border-primary/40'"
                    >
                        <input v-model="form.school_type" type="radio" :value="type.value" class="mt-0.5 size-5 shrink-0 accent-primary" />
                        <span class="min-w-0">
                            <span class="block font-medium">{{ type.label }}</span>
                            <span class="block text-xs text-muted-foreground">{{ type.description }}</span>
                        </span>
                    </label>
                </div>
                <InputError class="mt-2" :message="form.errors.school_type" />

                <details v-if="gekozenType" class="mt-3 text-sm">
                    <summary class="flex min-h-11 cursor-pointer items-center font-medium text-primary">Bekijk wat er wordt ingesteld</summary>
                    <dl class="mt-1 space-y-2">
                        <div v-for="regel in gekozenType.summary" :key="regel.key">
                            <dt class="text-xs text-muted-foreground">{{ regel.label }}</dt>
                            <dd>{{ regel.value }}</dd>
                        </div>
                    </dl>
                </details>
            </fieldset>

            <div class="rounded-xl border border-border bg-card p-5 shadow-sm">
                <p class="font-medium">Basis en uitbreidingen</p>
                <p class="mt-1 text-sm text-muted-foreground">
                    Zet in een keer de juiste functies aan. Je kunt er daarna per school nog van afwijken.
                </p>

                <div class="mt-4 grid gap-3 sm:grid-cols-3">
                    <label
                        v-for="pakket in packages"
                        :key="pakket.value"
                        class="flex cursor-pointer flex-col gap-1 rounded-lg border p-3 transition"
                        :class="form.package === pakket.value ? 'border-primary bg-primary/5' : 'border-border hover:border-primary/40'"
                    >
                        <span class="flex items-center gap-2">
                            <input v-model="form.package" type="radio" :value="pakket.value" class="size-4 accent-primary" />
                            <span class="text-sm font-medium">{{ pakket.label }}</span>
                        </span>
                        <span class="tabular text-sm font-semibold"
                            >{{ pakket.price }}<span class="text-xs font-normal text-muted-foreground"> /mnd</span></span
                        >
                        <span class="text-xs text-muted-foreground">{{ pakket.description }}</span>
                    </label>
                </div>

                <button
                    v-if="form.package"
                    type="button"
                    class="mt-3 text-xs text-muted-foreground underline underline-offset-4"
                    @click="form.package = ''"
                >
                    Geen basis
                </button>
                <InputError class="mt-2" :message="form.errors.package" />

                <div v-if="form.package" class="mt-5 border-t border-border pt-4">
                    <p class="text-sm font-medium">Uitbreidingen</p>
                    <div class="mt-3 grid gap-3 sm:grid-cols-3">
                        <div
                            v-for="uitbreiding in addons"
                            :key="uitbreiding.value"
                            class="flex flex-col gap-1 rounded-lg border p-3 transition"
                            :class="Number(form.addons[uitbreiding.value]) > 0 ? 'border-primary bg-primary/5' : 'border-border'"
                        >
                            <label v-if="!uitbreiding.perUnit" class="flex cursor-pointer items-center gap-2">
                                <input v-model="form.addons[uitbreiding.value]" type="checkbox" class="size-4 accent-primary" />
                                <span class="text-sm font-medium">{{ uitbreiding.label }}</span>
                            </label>
                            <label v-else class="flex items-center gap-2">
                                <input
                                    v-model.number="form.addons[uitbreiding.value]"
                                    type="number"
                                    min="0"
                                    max="50"
                                    class="h-9 w-16 rounded-lg border border-border bg-background px-2 text-sm"
                                />
                                <span class="text-sm font-medium">{{ uitbreiding.label }}</span>
                            </label>
                            <span class="tabular text-sm font-semibold"
                                >+{{ uitbreiding.price
                                }}<span class="text-xs font-normal text-muted-foreground">
                                    {{ uitbreiding.perUnit ? '/vestiging /mnd' : '/mnd' }}</span
                                ></span
                            >
                            <span class="text-xs text-muted-foreground">{{ uitbreiding.description }}</span>
                        </div>
                    </div>
                    <InputError class="mt-2" :message="(form.errors as Record<string, string>)['addons.vestigingen'] ?? form.errors.addons" />
                    <p v-if="totaal" class="mt-3 text-sm text-muted-foreground">
                        Totaal <span class="tabular font-semibold text-foreground">{{ totaal }}</span> per maand, excl. btw
                    </p>
                </div>
            </div>

            <div class="rounded-xl border border-border bg-card p-5 shadow-sm">
                <p class="font-medium">Contactgegevens</p>
                <p class="mt-1 text-sm text-muted-foreground">Van de school zelf. Blijft staan als de eigenaar wisselt.</p>

                <div class="mt-4 grid gap-4 sm:grid-cols-3">
                    <div class="grid gap-2">
                        <Label for="contact_name">Contactpersoon</Label>
                        <Input id="contact_name" v-model="form.contact_name" />
                        <InputError :message="form.errors.contact_name" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="contact_email">E-mailadres</Label>
                        <Input id="contact_email" v-model="form.contact_email" type="email" placeholder="info@school.nl" />
                        <InputError :message="form.errors.contact_email" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="contact_phone">Telefoon</Label>
                        <Input id="contact_phone" v-model="form.contact_phone" placeholder="06 12345678" />
                        <InputError :message="form.errors.contact_phone" />
                    </div>
                </div>

                <div class="mt-4 grid gap-2">
                    <Label for="notes">Aantekeningen <span class="text-muted-foreground">(alleen voor jou)</span></Label>
                    <textarea
                        id="notes"
                        v-model="form.notes"
                        rows="3"
                        maxlength="2000"
                        class="rounded-lg border border-input bg-background px-3 py-2 text-base outline-none focus:border-primary sm:text-sm"
                        placeholder="Afspraken, bijzonderheden, wat er speelt."
                    ></textarea>
                    <InputError :message="form.errors.notes" />
                </div>
            </div>

            <div v-if="!bewerken" class="rounded-xl border border-border bg-card p-5 shadow-sm">
                <p class="font-medium">Eigenaar</p>
                <p class="mt-1 text-sm text-muted-foreground">
                    Zonder eigenaar kan er niemand inloggen. Hij krijgt een e-mail om zelf een wachtwoord te kiezen; jij bedenkt er dus geen.
                </p>

                <div class="mt-4 grid gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="owner_name">Naam</Label>
                        <Input id="owner_name" v-model="form.owner_name" />
                        <InputError :message="form.errors.owner_name" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="owner_email">E-mailadres</Label>
                        <Input id="owner_email" v-model="form.owner_email" type="email" placeholder="naam@school.nl" />
                        <InputError :message="form.errors.owner_email" />
                    </div>
                </div>
            </div>

            <div class="flex items-center gap-3">
                <Button type="submit" :disabled="form.processing">
                    {{ bewerken ? 'Opslaan' : 'School aanmaken' }}
                </Button>
                <Link href="/beheer/scholen" class="inline-flex min-h-11 items-center text-sm text-muted-foreground underline underline-offset-4"
                    >Annuleren</Link
                >
            </div>
        </form>
    </PlatformLayout>
</template>
