<script setup lang="ts">
import Avatar from '@/components/Avatar.vue';
import MatchAnalyses, { type Analyse } from '@/components/trajectories/MatchAnalyses.vue';
import MediaGallery, { type Beeld } from '@/components/trajectories/MediaGallery.vue';
import TrajectoryForm from '@/components/trajectories/TrajectoryForm.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/vue3';
import { CalendarPlus, Check, Plus } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

/**
 * Alles van één klant bij elkaar. School en klant zien hetzelfde scherm; de
 * school heeft er knoppen bij.
 */
const props = defineProps<{
    player: { id: number; name: string; first_name: string; photo: string | null };
    trajectory: {
        id: number;
        name: string;
        goal: string | null;
        starts_on: string;
        ends_on: string | null;
        period: string;
        completed: boolean;
        done: number;
        total: number;
    } | null;
    trajectories: { id: number; name: string; completed: boolean }[];
    trainings: {
        id: number;
        date: string;
        time: string;
        location: string | null;
        trainers: string;
        note: string | null;
        state: 'done' | 'planned' | 'cancelled';
    }[];
    reports: { id: number; date: string; trainer: string | null; note: string | null }[] | null;
    analyses: Analyse[];
    media: Beeld[];
    can: { manage: boolean; delete: boolean; plan: boolean; request: boolean; deleteMedia: boolean };
    photoConsent: boolean;
}>();

const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: props.can.manage ? 'Trajecten' : 'Traject', href: '/trajecten' },
    { title: props.player.first_name, href: `/players/${props.player.id}/traject` },
]);

const bewerkt = ref(false);
const begint = ref(false);
const alles = ref(false);
watch(
    () => props.trajectory?.id,
    () => {
        bewerkt.value = begint.value = alles.value = false;
    },
);

const procent = computed(() => (props.trajectory?.total ? Math.round((props.trajectory.done / props.trajectory.total) * 100) : 0));

// Bij tien trainingen zoek je de volgende, niet die van twee maanden terug.
const eerste = computed(() => props.trainings.find((t) => t.state === 'planned')?.id);
const zichtbaar = computed(() => {
    if (alles.value || props.trainings.length <= 4) return props.trainings;
    const i = props.trainings.findIndex((t) => t.id === eerste.value);
    return i === -1 ? props.trainings.slice(-3) : props.trainings.slice(Math.max(0, i - 1), i + 3);
});

const kies = (id: number) => router.get(`/players/${props.player.id}/traject`, { traject: id }, { preserveScroll: true });
const afronden = (klaar: boolean) => router.patch('/trajecten/' + props.trajectory!.id, { completed: klaar }, { preserveScroll: true });
const verwijder = () => {
    if (confirm('Dit traject verwijderen? De trainingen, analyses en beelden blijven staan.')) router.delete('/trajecten/' + props.trajectory!.id);
};

const kaart = 'rounded-xl border border-border bg-card p-4 shadow-sm sm:p-5';
const link = 'inline-flex min-h-11 items-center text-sm font-medium text-primary underline underline-offset-4';
</script>

<template>
    <Head :title="'Traject van ' + player.first_name" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="mx-auto w-full max-w-2xl space-y-4 p-4">
            <div class="flex items-center gap-4">
                <Avatar :name="player.name" :photo="player.photo" size="size-14" />
                <div class="min-w-0">
                    <h1 class="break-words text-2xl font-semibold tracking-tight">{{ player.name }}</h1>
                    <Link v-if="can.manage" :href="'/players/' + player.id" :class="link">Naar de klantpagina</Link>
                </div>
            </div>

            <div v-if="trajectories.length > 1" class="flex flex-wrap gap-2" role="group" aria-label="Kies een traject">
                <button
                    v-for="t in trajectories"
                    :key="t.id"
                    type="button"
                    :aria-pressed="t.id === trajectory?.id"
                    class="min-h-11 rounded-lg border px-3 text-sm transition"
                    :class="t.id === trajectory?.id ? 'border-primary bg-primary/10 font-medium text-primary' : 'border-border hover:border-primary'"
                    @click="kies(t.id)"
                >
                    {{ t.name }}<span v-if="t.completed" class="font-normal text-muted-foreground"> (afgerond)</span>
                </button>
            </div>

            <!-- 1. Waar staan we -->
            <section v-if="trajectory" :class="kaart">
                <TrajectoryForm v-if="bewerkt" :player-id="player.id" :trajectory="trajectory" @klaar="bewerkt = false" />
                <template v-else>
                    <h2 class="break-words text-lg font-semibold">{{ trajectory.name }}</h2>
                    <p class="text-sm text-muted-foreground">{{ trajectory.period }}<template v-if="trajectory.completed"> · afgerond</template></p>
                    <template v-if="trajectory.total">
                        <p class="tabular mt-3 text-sm font-medium">
                            {{ trajectory.done }} van {{ trajectory.total }} {{ trajectory.total === 1 ? 'training' : 'trainingen' }} gedaan
                        </p>
                        <div class="mt-1 h-2 overflow-hidden rounded-full bg-secondary">
                            <div class="h-full rounded-full bg-primary" :style="{ width: procent + '%' }" />
                        </div>
                    </template>
                    <div v-if="trajectory.goal" class="mt-4">
                        <p class="text-xs font-medium text-muted-foreground">Hier werken jullie aan</p>
                        <p class="mt-0.5 whitespace-pre-line break-words text-sm">{{ trajectory.goal }}</p>
                    </div>
                    <div v-if="can.manage" class="mt-2 flex flex-wrap gap-x-5">
                        <button type="button" :class="link" @click="bewerkt = true">Aanpassen</button>
                        <button type="button" :class="link" @click="afronden(!trajectory.completed)">
                            {{ trajectory.completed ? 'Weer openen' : 'Afronden' }}
                        </button>
                        <button
                            v-if="can.delete"
                            type="button"
                            class="min-h-11 text-sm text-muted-foreground underline underline-offset-4"
                            @click="verwijder"
                        >
                            Verwijderen
                        </button>
                    </div>
                </template>
            </section>

            <section v-if="can.manage && begint" :class="kaart">
                <h2 class="mb-3 font-medium">Nieuw traject</h2>
                <TrajectoryForm :player-id="player.id" @klaar="begint = false" />
                <p class="mt-2 text-xs text-muted-foreground">Privétrainingen die in deze periode al in de agenda staan, gaan vanzelf mee.</p>
            </section>
            <button
                v-else-if="can.manage && (!trajectory || trajectory.completed)"
                type="button"
                class="inline-flex h-11 items-center gap-2 rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground"
                @click="begint = true"
            >
                <Plus class="size-4" /> Traject beginnen
            </button>

            <!-- 2. De trainingen -->
            <section v-if="trainings.length || can.plan" :class="kaart">
                <h2 class="font-medium">Trainingen</h2>
                <p v-if="!trainings.length" class="mt-1 text-sm text-muted-foreground">Er staat nog niets in de agenda.</p>
                <ul v-else class="mt-2 divide-y divide-border">
                    <li v-for="t in zichtbaar" :key="t.id">
                        <Link :href="'/trainings/' + t.id" class="flex min-h-11 items-start gap-3 py-2.5 text-sm transition hover:text-primary">
                            <span
                                class="mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full border"
                                :class="t.state === 'done' ? 'border-primary bg-primary text-primary-foreground' : 'border-border'"
                            >
                                <Check v-if="t.state === 'done'" class="size-3" />
                            </span>
                            <span class="min-w-0 flex-1" :class="t.state === 'cancelled' ? 'text-muted-foreground' : ''">
                                <span class="tabular block font-medium first-letter:uppercase" :class="t.state === 'cancelled' ? 'line-through' : ''"
                                    >{{ t.date }} · {{ t.time }}</span
                                >
                                <span class="block text-xs text-muted-foreground">
                                    {{
                                        [
                                            t.state === 'done'
                                                ? 'Geweest'
                                                : t.state === 'cancelled'
                                                  ? 'Afgezegd'
                                                  : t.id === eerste
                                                    ? 'De volgende'
                                                    : null,
                                            t.location,
                                            t.trainers,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')
                                    }}
                                </span>
                                <span v-if="t.note" class="mt-0.5 block break-words text-xs">{{ t.note }}</span>
                            </span>
                        </Link>
                    </li>
                </ul>
                <div class="flex flex-wrap gap-x-5">
                    <button v-if="zichtbaar.length < trainings.length" type="button" :class="link" @click="alles = true">
                        Alle {{ trainings.length }} trainingen
                    </button>
                    <Link v-if="can.plan" :href="'/privetraining/inplannen?speler=' + player.id" :class="[link, 'gap-1.5']"
                        ><CalendarPlus class="size-4" /> Training inplannen</Link
                    >
                </div>
            </section>

            <!-- 3. Het rapport -->
            <section v-if="reports !== null && (reports.length || can.manage)" :class="kaart">
                <h2 class="font-medium">Rapporten</h2>
                <p v-if="!reports.length" class="mt-1 text-sm text-muted-foreground">Nog geen rapport in deze periode.</p>
                <ul v-else class="mt-2 divide-y divide-border">
                    <li v-for="r in reports" :key="r.id" class="py-2.5 text-sm">
                        <p class="font-medium">
                            {{ r.date }}<span v-if="r.trainer" class="font-normal text-muted-foreground"> · {{ r.trainer }}</span>
                        </p>
                        <p v-if="r.note" class="mt-0.5 whitespace-pre-line break-words text-muted-foreground">{{ r.note }}</p>
                    </li>
                </ul>
                <div class="flex flex-wrap gap-x-5">
                    <Link v-if="can.manage" :href="'/players/' + player.id + '/reports/create'" :class="link">Rapport invullen</Link>
                    <Link v-if="reports.length" :href="'/players/' + player.id + '/progress'" :class="link">Cijfers en voortgang</Link>
                </div>
            </section>

            <!-- 4. Wedstrijden -->
            <section :class="kaart">
                <h2 class="mb-2 font-medium">Wedstrijdanalyses</h2>
                <MatchAnalyses :player-id="player.id" :items="analyses" :can-manage="can.manage" :can-request="can.request" />
            </section>

            <!-- 5. Beelden -->
            <section :class="kaart">
                <h2 class="mb-2 font-medium">Foto's en video's</h2>
                <MediaGallery
                    :player-id="player.id"
                    :player-name="player.first_name"
                    :items="media"
                    :can-upload="can.manage"
                    :can-delete="can.deleteMedia"
                    :consent="photoConsent"
                />
            </section>
        </div>
    </AppLayout>
</template>
