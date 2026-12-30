<script setup lang="ts">
import LoadMore from '@/components/LoadMore.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { type PageMeta } from '@/types/pagination';
import { Head, Link, router } from '@inertiajs/vue3';
import { FileDown, FileText, Search, Settings } from 'lucide-vue-next';
import { ref, watch } from 'vue';

/** Elke factuur, met de klant erbij: het antwoord op "van wie is die zestig euro?". */
const props = defineProps<{
    invoices: {
        id: number;
        number: string;
        customer: string;
        player: string | null;
        player_id: number | null;
        description: string;
        amount: string;
        issued_on: string;
        service_date: string | null;
        is_credit: boolean;
        credited_by: string | null;
        status: string | null;
        status_label: string | null;
    }[];
    invoicesPage: PageMeta;
    search: string;
    ready: boolean;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Facturen', href: '/facturen' }];

const zoek = ref(props.search);
let wachten: ReturnType<typeof setTimeout> | undefined;

watch(zoek, (term) => {
    clearTimeout(wachten);
    wachten = setTimeout(() => router.get('/facturen', term ? { search: term } : {}, { preserveState: true, replace: true }), 300);
});
</script>

<template>
    <Head title="Facturen" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="mx-auto w-full max-w-4xl p-4">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <h1 class="text-2xl font-semibold tracking-tight">Facturen</h1>
                    <p class="mt-1 text-sm text-muted-foreground">Per klant en per training, met een eigen nummer.</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Link
                        href="/exports"
                        class="inline-flex min-h-11 items-center gap-2 rounded-xl border border-border bg-card px-4 text-sm font-medium shadow-sm transition hover:border-primary"
                    >
                        <FileDown class="size-4" />
                        Voor de boekhouder
                    </Link>
                    <Link
                        href="/facturen/instellingen"
                        class="inline-flex min-h-11 items-center gap-2 rounded-xl border border-border bg-card px-4 text-sm font-medium shadow-sm transition hover:border-primary"
                    >
                        <Settings class="size-4" />
                        Instellingen
                    </Link>
                </div>
            </div>

            <div v-if="!ready" class="mt-6 rounded-xl border border-warning/30 bg-warning/5 p-4 text-sm">
                <p class="font-medium">Er worden nog geen facturen gemaakt</p>
                <p class="mt-1 text-muted-foreground">Vul je bedrijfsgegevens in; daarna komt er bij elke betaling vanzelf een factuur.</p>
                <Link
                    href="/facturen/instellingen"
                    class="mt-1 inline-flex min-h-11 items-center font-medium text-primary underline underline-offset-4"
                    >Facturen aanzetten</Link
                >
            </div>

            <div v-if="invoices.length || search" class="relative mt-6">
                <Search class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                <input
                    v-model="zoek"
                    type="search"
                    aria-label="Zoek een factuur"
                    placeholder="Zoek op nummer, klant of speler"
                    class="h-11 w-full rounded-lg border border-input bg-card pl-9 pr-3 text-base outline-none focus:border-primary sm:text-sm"
                />
            </div>

            <div v-if="invoices.length" class="mt-3 divide-y divide-border overflow-hidden rounded-xl border border-border bg-card shadow-sm">
                <div v-for="f in invoices" :key="f.id" class="flex items-start gap-3 p-3 sm:items-center sm:p-4">
                    <div class="min-w-0 flex-1">
                        <p class="font-medium">{{ f.customer }}</p>
                        <p class="break-words text-xs text-muted-foreground">
                            <span class="tabular">{{ f.number }}</span> · {{ f.description
                            }}<template v-if="f.player && f.player !== f.customer"> · {{ f.player }}</template>
                        </p>
                        <p class="tabular mt-0.5 text-xs text-muted-foreground">
                            Factuur van {{ f.issued_on }}<template v-if="f.service_date"> · training {{ f.service_date }}</template>
                        </p>
                        <p v-if="f.credited_by" class="text-xs text-muted-foreground">Vervallen met creditfactuur {{ f.credited_by }}</p>
                    </div>
                    <div class="shrink-0 text-right">
                        <p class="tabular font-semibold">{{ f.amount }}</p>
                        <p
                            v-if="f.status_label"
                            class="mt-1 text-xs font-medium"
                            :class="f.status === 'paid' ? 'text-primary' : f.status === 'open' ? 'text-warning' : 'text-muted-foreground'"
                        >
                            {{ f.status_label }}
                        </p>
                        <p v-else-if="f.is_credit" class="mt-1 text-xs text-muted-foreground">Creditfactuur</p>
                    </div>
                    <a
                        :href="'/facturen/' + f.id"
                        class="flex size-11 shrink-0 items-center justify-center rounded-lg border border-border text-muted-foreground transition hover:border-primary hover:text-primary"
                        :aria-label="'Factuur ' + f.number + ' downloaden'"
                    >
                        <FileText class="size-4" />
                    </a>
                </div>
            </div>
            <LoadMore
                v-if="invoices.length"
                prop="invoices"
                meta-prop="invoicesPage"
                :meta="invoicesPage"
                noun="facturen"
                label="Oudere facturen tonen"
            />

            <div v-else class="mt-4 rounded-2xl border border-dashed border-border bg-card/50 p-10 text-center">
                <p class="font-medium">{{ search ? 'Niets gevonden' : 'Nog geen facturen' }}</p>
                <p class="mt-1 text-sm text-muted-foreground">
                    {{ search ? 'Zoek op een ander nummer of een andere naam.' : 'De eerste komt zodra er een betaalverzoek uitgaat.' }}
                </p>
            </div>
        </div>
    </AppLayout>
</template>
