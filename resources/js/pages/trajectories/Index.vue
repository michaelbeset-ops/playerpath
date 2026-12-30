<script setup lang="ts">
import Avatar from '@/components/Avatar.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/vue3';
import { ChevronRight, Search } from 'lucide-vue-next';
import { computed, ref } from 'vue';

/** De school: alle lopende trajecten. Een ouder met meer kinderen kiest hier een kind. */
interface Traject {
    id: number;
    name: string;
    player: { id: number; name: string; photo: string | null };
    done: number;
    total: number;
    next: string | null;
}

const props = defineProps<{
    manage: boolean;
    players: { id: number; name: string; photo: string | null }[];
    trajectories: Traject[];
    finished: Traject[];
    requests: { id: number; player_id: number; player: string; opponent: string; played_on: string }[];
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: props.manage ? 'Trajecten' : 'Traject', href: '/trajecten' }];

const zoek = ref('');
const gevonden = computed(() => {
    const term = zoek.value.trim().toLowerCase();
    return term === '' ? [] : props.players.filter((p) => p.name.toLowerCase().includes(term)).slice(0, 6);
});

const rij = 'flex min-h-14 items-center gap-3 rounded-xl border border-border bg-card p-3 shadow-sm transition hover:border-primary';
</script>

<template>
    <Head :title="manage ? 'Trajecten' : 'Traject'" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="mx-auto w-full max-w-2xl p-4">
            <h1 class="text-2xl font-semibold tracking-tight">{{ manage ? 'Trajecten' : 'Van wie wil je het traject zien?' }}</h1>

            <div v-if="!manage" class="mt-4 space-y-2">
                <Link v-for="p in players" :key="p.id" :href="`/players/${p.id}/traject`" :class="rij">
                    <Avatar :name="p.name" :photo="p.photo" />
                    <span class="flex-1 font-medium">{{ p.name }}</span>
                    <ChevronRight class="size-4 text-muted-foreground" />
                </Link>
            </div>

            <template v-else>
                <p class="mt-1 text-sm text-muted-foreground">Per klant de trainingen, wedstrijdanalyses, foto's en video's bij elkaar.</p>

                <section v-if="requests.length" class="mt-4 rounded-xl border border-warning/30 bg-warning/10 p-4">
                    <h2 class="font-medium">Wacht op je analyse</h2>
                    <Link
                        v-for="r in requests"
                        :key="r.id"
                        :href="`/players/${r.player_id}/traject`"
                        class="flex min-h-11 items-center justify-between gap-3 text-sm"
                    >
                        <span
                            ><span class="font-medium">{{ r.player }}</span> tegen {{ r.opponent }}, {{ r.played_on }}</span
                        >
                        <ChevronRight class="size-4 shrink-0" />
                    </Link>
                </section>

                <div class="relative mt-4">
                    <Search class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input
                        v-model="zoek"
                        type="search"
                        aria-label="Zoek een klant"
                        placeholder="Zoek een klant"
                        class="h-11 w-full rounded-lg border border-input bg-background pl-9 pr-3 text-base outline-none focus:border-primary sm:text-sm"
                    />
                </div>
                <div v-if="zoek.trim()" class="mt-2 space-y-2">
                    <Link v-for="p in gevonden" :key="p.id" :href="`/players/${p.id}/traject`" :class="rij">
                        <Avatar :name="p.name" :photo="p.photo" />
                        <span class="min-w-0 flex-1 truncate font-medium">{{ p.name }}</span>
                        <ChevronRight class="size-4 text-muted-foreground" />
                    </Link>
                    <p v-if="!gevonden.length" class="text-sm text-muted-foreground">Niemand gevonden.</p>
                </div>

                <template
                    v-for="groep in [
                        { naam: 'Lopend', lijst: trajectories },
                        { naam: 'Afgerond', lijst: finished },
                    ]"
                    :key="groep.naam"
                >
                    <section v-if="groep.lijst.length" class="mt-6">
                        <h2 class="font-medium">{{ groep.naam }}</h2>
                        <div class="mt-2 space-y-2">
                            <Link v-for="t in groep.lijst" :key="t.id" :href="`/players/${t.player.id}/traject?traject=${t.id}`" :class="rij">
                                <Avatar :name="t.player.name" :photo="t.player.photo" />
                                <span class="min-w-0 flex-1">
                                    <span class="block break-words font-medium">{{ t.player.name }}</span>
                                    <span class="block break-words text-xs text-muted-foreground">{{ t.name }}</span>
                                    <span v-if="t.next" class="tabular block text-xs text-muted-foreground">Volgende: {{ t.next }}</span>
                                </span>
                                <span v-if="t.total" class="tabular shrink-0 text-sm font-medium">{{ t.done }} van {{ t.total }}</span>
                            </Link>
                        </div>
                    </section>
                </template>

                <p v-if="!trajectories.length && !finished.length" class="mt-6 text-sm text-muted-foreground">
                    Nog geen trajecten. Zoek een klant om er een te beginnen, of plan een reeks privétrainingen in en maak er meteen een traject van.
                </p>
            </template>
        </div>
    </AppLayout>
</template>
