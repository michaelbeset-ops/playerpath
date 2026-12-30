<script setup lang="ts">
import { uploadMelding, verstuurBeeld } from '@/lib/beeldUpload';
import { router } from '@inertiajs/vue3';
import { Download, ImagePlus, Play, Trash2, X } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

/** Foto's en video's van één klant: bekijken, en voor de school plaatsen. */
export interface Beeld {
    id: number;
    kind: 'photo' | 'video';
    caption: string | null;
    date: string;
    until: string;
}

const props = defineProps<{
    playerId: number;
    playerName: string;
    items: Beeld[];
    canUpload: boolean;
    canDelete: boolean;
    consent: boolean;
}>();

const open = ref<Beeld | null>(null);
const bijschrift = ref('');
const bezig = ref<{ nummer: number; van: number; deel: number } | null>(null);
const fout = ref<string | null>(null);

const procent = computed(() => (bezig.value ? Math.round(((bezig.value.nummer - 1 + bezig.value.deel) / bezig.value.van) * 100) : 0));

const kies = async (event: Event) => {
    const veld = event.target as HTMLInputElement;
    const bestanden = [...(veld.files ?? [])];
    veld.value = '';
    fout.value = null;

    try {
        for (const [i, bestand] of bestanden.entries()) {
            bezig.value = { nummer: i + 1, van: bestanden.length, deel: 0 };
            await verstuurBeeld(props.playerId, bestand, bijschrift.value, (deel) => (bezig.value = { nummer: i + 1, van: bestanden.length, deel }));
        }
        bijschrift.value = '';
    } catch (e) {
        fout.value = uploadMelding(e);
    } finally {
        bezig.value = null;
        router.reload({ only: ['media'] });
    }
};

const verwijder = (beeld: Beeld) => {
    if (!confirm('Dit beeld verwijderen? Dat kan niet ongedaan worden gemaakt.')) return;
    router.delete('/beelden/' + beeld.id, { preserveScroll: true, onSuccess: () => (open.value = null) });
};

const toets = (e: KeyboardEvent) => e.key === 'Escape' && (open.value = null);
// Een half verstuurde video is weg als je de pagina sluit.
const waarschuw = (e: BeforeUnloadEvent) => bezig.value && e.preventDefault();
onMounted(() => {
    document.addEventListener('keydown', toets);
    window.addEventListener('beforeunload', waarschuw);
});
onBeforeUnmount(() => {
    document.removeEventListener('keydown', toets);
    window.removeEventListener('beforeunload', waarschuw);
});
</script>

<template>
    <div>
        <div v-if="canUpload" class="rounded-lg bg-secondary p-3">
            <p v-if="!consent" class="mb-3 text-sm text-warning">
                Er is nog geen toestemming voor beeld vastgelegd voor {{ playerName }}. Vraag dat eerst aan de ouder.
            </p>
            <input
                v-model="bijschrift"
                type="text"
                maxlength="200"
                aria-label="Bijschrift"
                placeholder="Bijschrift (mag leeg)"
                :disabled="!!bezig"
                class="h-11 w-full rounded-lg border border-input bg-background px-3 text-base outline-none focus:border-primary sm:text-sm"
            />
            <label
                class="mt-2 inline-flex h-11 cursor-pointer items-center gap-2 rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground focus-within:ring-2 focus-within:ring-ring"
                :class="bezig ? 'pointer-events-none opacity-60' : ''"
            >
                <ImagePlus class="size-4" />
                Foto's of video's kiezen
                <input
                    type="file"
                    class="sr-only"
                    multiple
                    accept="image/*,video/mp4,video/quicktime,video/webm"
                    :disabled="!!bezig"
                    @change="kies"
                />
            </label>
            <div v-if="bezig" class="mt-3" aria-live="polite">
                <p class="text-sm">
                    Versturen{{ bezig.van > 1 ? ` (${bezig.nummer} van ${bezig.van})` : '' }}... {{ procent }}%. Laat dit scherm open.
                </p>
                <div class="mt-1 h-2 overflow-hidden rounded-full bg-border">
                    <div class="h-full bg-primary transition-all" :style="{ width: procent + '%' }" />
                </div>
            </div>
            <p v-if="fout" role="alert" class="mt-2 text-sm text-destructive">{{ fout }}</p>
        </div>

        <p v-if="!items.length" class="text-sm text-muted-foreground" :class="canUpload ? 'mt-3' : ''">Nog geen foto's of video's.</p>
        <div v-else class="grid grid-cols-2 gap-2 sm:grid-cols-3" :class="canUpload ? 'mt-3' : ''">
            <button
                v-for="beeld in items"
                :key="beeld.id"
                type="button"
                class="group relative aspect-square overflow-hidden rounded-lg border border-border bg-secondary text-left"
                :aria-label="(beeld.kind === 'video' ? 'Video' : 'Foto') + ' van ' + beeld.date + (beeld.caption ? ': ' + beeld.caption : '')"
                @click="open = beeld"
            >
                <img v-if="beeld.kind === 'photo'" :src="'/beelden/' + beeld.id" alt="" loading="lazy" class="size-full object-cover" />
                <template v-else>
                    <video :src="'/beelden/' + beeld.id + '#t=0.1'" preload="metadata" muted playsinline class="size-full object-cover" />
                    <span class="absolute inset-0 flex items-center justify-center">
                        <span class="flex size-11 items-center justify-center rounded-full bg-background/90 text-foreground"
                            ><Play class="size-5"
                        /></span>
                    </span>
                </template>
                <span v-if="beeld.caption" class="absolute inset-x-0 bottom-0 truncate bg-background/90 px-2 py-1 text-xs">{{ beeld.caption }}</span>
            </button>
        </div>
        <p v-if="items.length" class="mt-2 text-xs text-muted-foreground">
            Alleen de school en het gezin zien deze beelden. Ze worden vanzelf verwijderd; bewaar zelf wat je wilt houden.
        </p>

        <Teleport to="body">
            <div
                v-if="open"
                class="theme-donker fixed inset-0 z-50 flex flex-col bg-background text-foreground"
                role="dialog"
                aria-modal="true"
                aria-label="Beeld bekijken"
            >
                <div class="flex items-center justify-between gap-2 p-2 pt-[max(0.5rem,env(safe-area-inset-top))]">
                    <p class="min-w-0 truncate pl-2 text-sm">{{ open.caption ?? open.date }}</p>
                    <button type="button" class="flex size-11 shrink-0 items-center justify-center" aria-label="Sluiten" @click="open = null">
                        <X class="size-5" />
                    </button>
                </div>
                <div class="flex min-h-0 flex-1 items-center justify-center p-2" @click.self="open = null">
                    <img
                        v-if="open.kind === 'photo'"
                        :src="'/beelden/' + open.id"
                        :alt="open.caption ?? 'Foto'"
                        class="max-h-full max-w-full object-contain"
                    />
                    <video v-else :key="open.id" :src="'/beelden/' + open.id" controls autoplay playsinline class="max-h-full max-w-full" />
                </div>
                <div class="flex items-center justify-between gap-2 p-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] text-sm">
                    <span class="pl-2 text-xs text-muted-foreground">Te zien tot {{ open.until }}</span>
                    <span class="flex">
                        <a :href="'/beelden/' + open.id + '/download'" class="inline-flex h-11 items-center gap-2 px-3 font-medium"
                            ><Download class="size-4" /> Bewaren</a
                        >
                        <button
                            v-if="canDelete"
                            type="button"
                            class="flex size-11 items-center justify-center text-destructive"
                            aria-label="Verwijderen"
                            @click="verwijder(open)"
                        >
                            <Trash2 class="size-4" />
                        </button>
                    </span>
                </div>
            </div>
        </Teleport>
    </div>
</template>
