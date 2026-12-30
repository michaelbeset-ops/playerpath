<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { router, useForm } from '@inertiajs/vue3';
import { ExternalLink, Plus } from 'lucide-vue-next';
import { ref } from 'vue';

/** Wedstrijdanalyses: de klant vraagt er een aan, de school schrijft hem. */
export interface Analyse {
    id: number;
    opponent: string;
    played_on: string;
    question: string | null;
    video_url: string | null;
    analysis: string | null;
    analyst: string | null;
    done: boolean;
    can_delete: boolean;
}

const props = defineProps<{ playerId: number; items: Analyse[]; canManage: boolean; canRequest: boolean }>();

const nieuw = ref(false);
const form = useForm({ opponent: '', played_on: '', question: '', video_url: '', analysis: '' });
const verstuur = () =>
    form
        // Een klant stuurt geen analyse mee, ook geen lege.
        .transform(({ analysis, ...rest }) => (props.canManage ? { ...rest, analysis } : rest))
        .post(`/players/${props.playerId}/wedstrijdanalyses`, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                nieuw.value = false;
            },
        });

const schrijft = ref<number | null>(null);
const antwoord = useForm({ analysis: '' });
const begin = (a: Analyse) => {
    schrijft.value = a.id;
    antwoord.clearErrors();
    antwoord.analysis = a.analysis ?? '';
};
const bewaar = (a: Analyse) => antwoord.patch('/wedstrijdanalyses/' + a.id, { preserveScroll: true, onSuccess: () => (schrijft.value = null) });

const verwijder = (a: Analyse) => {
    if (confirm(a.done ? 'Deze analyse verwijderen?' : 'Deze aanvraag intrekken?')) {
        router.delete('/wedstrijdanalyses/' + a.id, { preserveScroll: true });
    }
};

const veld = 'mt-1 h-11 w-full min-w-0 rounded-lg border border-input bg-background px-3 text-base outline-none focus:border-primary sm:text-sm';
const vak = 'mt-1 w-full rounded-lg border border-input bg-background px-3 py-2 text-base outline-none focus:border-primary sm:text-sm';
const link = 'inline-flex min-h-11 items-center text-sm font-medium text-primary underline underline-offset-4';
</script>

<template>
    <div>
        <p v-if="!items.length && !nieuw" class="text-sm text-muted-foreground">
            {{ canRequest ? 'Laat de trainer meekijken naar een wedstrijd. Een link naar de beelden is genoeg.' : 'Nog geen wedstrijdanalyses.' }}
        </p>

        <ul v-if="items.length" class="divide-y divide-border">
            <li v-for="a in items" :key="a.id" class="py-3 first:pt-0">
                <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                    <p class="font-medium">Tegen {{ a.opponent }}</p>
                    <p class="text-xs text-muted-foreground">{{ a.played_on }}</p>
                </div>
                <p v-if="a.question" class="mt-1 whitespace-pre-line break-words text-sm text-muted-foreground">{{ a.question }}</p>
                <a v-if="a.video_url" :href="a.video_url" target="_blank" rel="noopener noreferrer nofollow" :class="[link, 'gap-1.5']"
                    >Beelden bekijken <ExternalLink class="size-3.5"
                /></a>

                <form v-if="schrijft === a.id" class="mt-2" @submit.prevent="bewaar(a)">
                    <label class="text-sm font-medium"
                        >Je analyse
                        <textarea v-model="antwoord.analysis" rows="6" maxlength="10000" :class="vak" />
                    </label>
                    <InputError :message="antwoord.errors.analysis" />
                    <div class="mt-2 flex gap-3">
                        <Button type="submit" class="h-11" :disabled="antwoord.processing">{{
                            a.done ? 'Opslaan' : 'Versturen naar de klant'
                        }}</Button>
                        <button type="button" class="min-h-11 text-sm text-muted-foreground" @click="schrijft = null">Annuleren</button>
                    </div>
                </form>
                <template v-else>
                    <div v-if="a.done" class="mt-2 rounded-lg bg-secondary p-3">
                        <p class="whitespace-pre-line break-words text-sm">{{ a.analysis }}</p>
                        <p v-if="a.analyst" class="mt-2 text-xs text-muted-foreground">{{ a.analyst }}</p>
                    </div>
                    <p v-else class="mt-1 text-sm font-medium text-warning">
                        {{ canManage ? 'De klant wacht op je analyse.' : 'De trainer gaat ernaar kijken. Je krijgt bericht.' }}
                    </p>
                    <div class="flex flex-wrap gap-x-5">
                        <button v-if="canManage" type="button" :class="link" @click="begin(a)">
                            {{ a.done ? 'Aanpassen' : 'Analyse schrijven' }}
                        </button>
                        <button
                            v-if="a.can_delete"
                            type="button"
                            class="min-h-11 text-sm text-muted-foreground underline underline-offset-4"
                            @click="verwijder(a)"
                        >
                            {{ a.done || canManage ? 'Verwijderen' : 'Intrekken' }}
                        </button>
                    </div>
                </template>
            </li>
        </ul>

        <form v-if="nieuw" class="mt-3 grid gap-3 rounded-lg bg-secondary p-3 sm:grid-cols-2" @submit.prevent="verstuur">
            <label class="text-sm font-medium">
                Tegenstander
                <input v-model="form.opponent" type="text" maxlength="80" :class="veld" />
                <InputError :message="form.errors.opponent" />
            </label>
            <label class="text-sm font-medium">
                Gespeeld op
                <input v-model="form.played_on" type="date" :class="veld" />
                <InputError :message="form.errors.played_on" />
            </label>
            <label class="text-sm font-medium sm:col-span-2">
                Link naar de beelden <span class="font-normal text-muted-foreground">(mag leeg)</span>
                <input v-model="form.video_url" type="url" inputmode="url" placeholder="https://" :class="veld" />
                <InputError :message="form.errors.video_url" />
            </label>
            <label v-if="!canManage" class="text-sm font-medium sm:col-span-2">
                Waar moet de trainer op letten? <span class="font-normal text-muted-foreground">(mag leeg)</span>
                <textarea v-model="form.question" rows="3" maxlength="1000" :class="vak" />
                <InputError :message="form.errors.question" />
            </label>
            <label v-else class="text-sm font-medium sm:col-span-2">
                Je analyse
                <textarea v-model="form.analysis" rows="6" maxlength="10000" :class="vak" />
                <InputError :message="form.errors.analysis" />
            </label>
            <div class="flex gap-3 sm:col-span-2">
                <Button type="submit" class="h-11" :disabled="form.processing">{{ canManage ? 'Versturen naar de klant' : 'Aanvragen' }}</Button>
                <button type="button" class="min-h-11 text-sm text-muted-foreground" @click="nieuw = false">Annuleren</button>
            </div>
        </form>
        <button
            v-else-if="canManage || canRequest"
            type="button"
            class="mt-3 inline-flex h-11 items-center gap-2 rounded-lg border border-border px-4 text-sm font-medium transition hover:border-primary"
            @click="nieuw = true"
        >
            <Plus class="size-4" />
            {{ canManage ? 'Analyse schrijven' : 'Analyse aanvragen' }}
        </button>
    </div>
</template>
