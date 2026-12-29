<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { useForm } from '@inertiajs/vue3';
import { CalendarPlus, LoaderCircle } from 'lucide-vue-next';
import { watch } from 'vue';

/**
 * Een aangevraagde privétraining in de agenda zetten, met wat er met de ouder
 * is afgesproken. Staat in de aanvraag zelf, naast het telefoonnummer: dat
 * scherm heb je open terwijl je belt.
 */
const props = defineProps<{
    enrollment: { id: number; order_total: string | null; order_status: string | null; status: string; location_id: number | null };
    trainers: { id: number; name: string }[];
    locations: { id: number; name: string }[];
}>();

const emit = defineEmits<{ close: [] }>();

const form = useForm({
    date: '',
    starts_at: '16:00',
    ends_at: '17:00',
    // Eén trainer: dan valt er niets te kiezen. Anders kiest de school bewust.
    user_id: props.trainers.length === 1 ? props.trainers[0].id : (null as number | null),
    location_id: props.locations.some((l) => l.id === props.enrollment.location_id) ? props.enrollment.location_id : (null as number | null),
});

// De eindtijd schuift mee met de begintijd, zodat de duur gelijk blijft.
const minuten = (tijd: string) => Number(tijd.slice(0, 2)) * 60 + Number(tijd.slice(3, 5));

watch(
    () => form.starts_at,
    (nieuw, oud) => {
        if (!nieuw || !oud || !form.ends_at) return;
        const eind = minuten(nieuw) + minuten(form.ends_at) - minuten(oud);
        if (eind <= minuten(nieuw) || eind >= 24 * 60) return;
        form.ends_at = String(Math.floor(eind / 60)).padStart(2, '0') + ':' + String(eind % 60).padStart(2, '0');
    },
);

const planIn = () =>
    form.post('/enrollments/' + props.enrollment.id + '/inplannen', {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    });

const veld = 'mt-1 h-11 w-full min-w-0 rounded-lg border border-input bg-background px-3 text-base outline-none focus:border-primary';
const id = (naam: string) => naam + '_' + props.enrollment.id;
</script>

<template>
    <form class="grid gap-3 rounded-lg border border-border bg-background p-3 sm:p-4" @submit.prevent="planIn">
        <p class="font-medium">Wat heb je afgesproken?</p>

        <div>
            <label :for="id('datum')" class="block text-sm font-medium">Datum</label>
            <input :id="id('datum')" v-model="form.date" type="date" required :class="veld" />
            <InputError :message="form.errors.date" />
        </div>

        <div class="grid grid-cols-2 gap-3">
            <div>
                <label :for="id('van')" class="block text-sm font-medium">Van</label>
                <input :id="id('van')" v-model="form.starts_at" type="time" required :class="veld" />
                <InputError :message="form.errors.starts_at" />
            </div>
            <div>
                <label :for="id('tot')" class="block text-sm font-medium">Tot</label>
                <input :id="id('tot')" v-model="form.ends_at" type="time" required :class="veld" />
                <InputError :message="form.errors.ends_at" />
            </div>
        </div>

        <div class="grid gap-3 sm:grid-cols-2">
            <div>
                <label :for="id('trainer')" class="block text-sm font-medium">Trainer</label>
                <select :id="id('trainer')" v-model="form.user_id" :class="veld">
                    <option :value="null">Nog niet bekend</option>
                    <option v-for="trainer in trainers" :key="trainer.id" :value="trainer.id">{{ trainer.name }}</option>
                </select>
                <InputError :message="form.errors.user_id" />
            </div>
            <div>
                <label :for="id('locatie')" class="block text-sm font-medium">Locatie</label>
                <select :id="id('locatie')" v-model="form.location_id" :class="veld">
                    <option :value="null">Zoals bij het aanbod</option>
                    <option v-for="locatie in locations" :key="locatie.id" :value="locatie.id">{{ locatie.name }}</option>
                </select>
                <InputError :message="form.errors.location_id" />
            </div>
        </div>

        <p class="text-sm text-muted-foreground">
            De training komt in de agenda en de ouder krijgt bericht met datum en tijd<template
                v-if="enrollment.status === 'awaiting_approval' && enrollment.order_total"
                >, plus het betaalverzoek van {{ enrollment.order_total }}</template
            >.
        </p>

        <div class="flex flex-wrap gap-2">
            <button
                type="submit"
                :disabled="form.processing"
                class="inline-flex min-h-11 items-center gap-2 rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground disabled:opacity-50"
            >
                <LoaderCircle v-if="form.processing" class="size-4 animate-spin" />
                <CalendarPlus v-else class="size-4" />
                In de agenda zetten
            </button>
            <button
                type="button"
                class="inline-flex min-h-11 items-center rounded-lg px-3 text-sm text-muted-foreground hover:text-foreground"
                @click="emit('close')"
            >
                Terug
            </button>
        </div>
    </form>
</template>
