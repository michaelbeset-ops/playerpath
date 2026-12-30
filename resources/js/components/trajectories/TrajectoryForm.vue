<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { useForm } from '@inertiajs/vue3';

/** Een traject beginnen of aanpassen. */
const props = defineProps<{
    playerId: number;
    trajectory?: { id: number; name: string; goal: string | null; starts_on: string; ends_on: string | null } | null;
}>();
const emit = defineEmits<{ klaar: [] }>();

// De datum van hier, niet die van Greenwich: rond middernacht scheelt dat een dag.
const datum = (d: Date) => [d.getFullYear(), String(d.getMonth() + 1).padStart(2, '0'), String(d.getDate()).padStart(2, '0')].join('-');
const eind = new Date();
eind.setDate(eind.getDate() + 70);

const form = useForm({
    name: props.trajectory?.name ?? 'Traject van 10 weken',
    goal: props.trajectory?.goal ?? '',
    starts_on: props.trajectory?.starts_on ?? datum(new Date()),
    ends_on: props.trajectory ? (props.trajectory.ends_on ?? '') : datum(eind),
});

const opslaan = () => {
    const klaar = { preserveScroll: true, onSuccess: () => emit('klaar') };
    if (props.trajectory) form.patch('/trajecten/' + props.trajectory.id, klaar);
    else form.post(`/players/${props.playerId}/trajecten`, klaar);
};

const veld = 'mt-1 h-11 w-full min-w-0 rounded-lg border border-input bg-background px-3 text-base outline-none focus:border-primary sm:text-sm';
</script>

<template>
    <form class="grid grid-cols-2 gap-3" @submit.prevent="opslaan">
        <label class="col-span-2 text-sm font-medium">
            Naam
            <input v-model="form.name" type="text" maxlength="80" :class="veld" />
            <InputError :message="form.errors.name" />
        </label>
        <label class="text-sm font-medium">
            Begin
            <input v-model="form.starts_on" type="date" :class="veld" />
            <InputError :message="form.errors.starts_on" />
        </label>
        <label class="text-sm font-medium">
            Einde
            <input v-model="form.ends_on" type="date" :class="veld" />
            <InputError :message="form.errors.ends_on" />
        </label>
        <label class="col-span-2 text-sm font-medium">
            Waar werken jullie naartoe? <span class="font-normal text-muted-foreground">(mag leeg)</span>
            <textarea
                v-model="form.goal"
                rows="3"
                maxlength="1000"
                class="mt-1 w-full rounded-lg border border-input bg-background px-3 py-2 text-base outline-none focus:border-primary sm:text-sm"
            />
            <InputError :message="form.errors.goal" />
        </label>
        <div class="col-span-2 flex gap-3">
            <Button type="submit" class="h-11" :disabled="form.processing">{{ trajectory ? 'Opslaan' : 'Traject beginnen' }}</Button>
            <button type="button" class="min-h-11 text-sm text-muted-foreground" @click="emit('klaar')">Annuleren</button>
        </div>
    </form>
</template>
