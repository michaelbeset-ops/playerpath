<script setup lang="ts">
import CallButton from '@/components/CallButton.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Head, useForm } from '@inertiajs/vue3';
import { CalendarDays, CheckCircle2, LoaderCircle, MapPin, UserCog } from 'lucide-vue-next';
import { ref } from 'vue';

/** Antwoorden op een voorstel voor een privétraining, via de link in de mail en zonder inlog. */
const props = defineProps<{
    sender: { name: string; phone: string | null };
    proposal: {
        child: string;
        day: string;
        time: string;
        trainer: string | null;
        location: string | null;
        message: string | null;
        status: string;
    };
    open: boolean;
    answerUrl: string;
}>();

const weigert = ref(false);
const form = useForm<{ accept: boolean; reply: string; answer?: string }>({ accept: true, reply: '' });

const antwoord = (ja: boolean) => {
    form.accept = ja;
    form.post(props.answerUrl);
};
</script>

<template>
    <Head title="Voorstel privétraining" />

    <div class="flex min-h-svh justify-center bg-background px-4 py-10 text-foreground">
        <div class="w-full max-w-md">
            <p class="text-xs uppercase tracking-widest text-muted-foreground">Voorstel van</p>
            <p class="break-words text-lg font-semibold">{{ sender.name }}</p>

            <div v-if="!open" class="mt-6 rounded-2xl border border-border bg-card p-6 shadow-sm">
                <template v-if="proposal.status === 'accepted'">
                    <CheckCircle2 class="size-7 text-primary" />
                    <h1 class="mt-2 text-xl font-semibold">De training staat vast</h1>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{ proposal.child }} heeft privétraining op {{ proposal.day }}, van {{ proposal.time }}. Je krijgt een bevestiging per e-mail.
                    </p>
                </template>
                <template v-else-if="proposal.status === 'declined'">
                    <h1 class="text-xl font-semibold">Je antwoord is verstuurd</h1>
                    <p class="mt-1 text-sm text-muted-foreground">{{ sender.name }} neemt contact met je op voor een ander moment.</p>
                </template>
                <template v-else-if="proposal.status === 'taken'">
                    <h1 class="text-xl font-semibold">Dit moment is net vergeven</h1>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Er is niets ingepland. {{ sender.name }} weet ervan en stuurt je een nieuw voorstel.
                    </p>
                </template>
                <template v-else>
                    <h1 class="text-xl font-semibold">Dit voorstel is verlopen</h1>
                    <p class="mt-1 text-sm text-muted-foreground">Neem contact op met {{ sender.name }} voor een nieuw moment.</p>
                </template>
            </div>

            <div v-else class="mt-6 rounded-2xl border border-border bg-card p-6 shadow-sm">
                <h1 class="text-xl font-semibold">Komt dit moment uit?</h1>
                <p class="mt-1 text-sm text-muted-foreground">Privétraining voor {{ proposal.child }}</p>

                <div class="mt-4 space-y-3 text-sm">
                    <p class="flex items-start gap-3">
                        <CalendarDays class="mt-0.5 size-5 shrink-0 text-primary" />
                        <span>
                            <span class="block text-base font-semibold first-letter:uppercase">{{ proposal.day }}</span>
                            <span class="tabular">{{ proposal.time }}</span>
                        </span>
                    </p>
                    <p v-if="proposal.location" class="flex items-start gap-3">
                        <MapPin class="mt-0.5 size-5 shrink-0 text-muted-foreground" />{{ proposal.location }}
                    </p>
                    <p v-if="proposal.trainer" class="flex items-start gap-3">
                        <UserCog class="mt-0.5 size-5 shrink-0 text-muted-foreground" />{{ proposal.trainer }}
                    </p>
                    <p v-if="proposal.message" class="whitespace-pre-line break-words rounded-lg bg-secondary p-3">{{ proposal.message }}</p>
                </div>

                <div v-if="!weigert" class="mt-6 grid gap-2">
                    <Button type="button" class="min-h-11 w-full" :disabled="form.processing" @click="antwoord(true)">
                        <LoaderCircle v-if="form.processing" class="mr-2 size-4 animate-spin" />
                        Ja, dit komt uit
                    </Button>
                    <button
                        type="button"
                        class="min-h-11 rounded-lg border border-border text-sm font-medium transition hover:border-primary"
                        @click="weigert = true"
                    >
                        Nee, een ander moment
                    </button>
                </div>

                <form v-else class="mt-6 grid gap-3" @submit.prevent="antwoord(false)">
                    <div>
                        <label for="reply" class="text-sm font-medium"
                            >Wanneer kan het wel? <span class="text-muted-foreground">(optioneel)</span></label
                        >
                        <textarea
                            id="reply"
                            v-model="form.reply"
                            rows="3"
                            class="mt-1 w-full rounded-lg border border-input bg-background px-3 py-2 text-base outline-none focus:border-primary"
                        ></textarea>
                        <InputError :message="form.errors.reply" />
                    </div>
                    <Button type="submit" class="min-h-11 w-full" :disabled="form.processing">
                        <LoaderCircle v-if="form.processing" class="mr-2 size-4 animate-spin" />
                        Versturen
                    </Button>
                    <button type="button" class="min-h-11 text-sm text-muted-foreground hover:text-foreground" @click="weigert = false">Terug</button>
                </form>
                <InputError class="mt-2" :message="form.errors.answer" />
            </div>

            <CallButton v-if="sender.phone" class="mt-4" :phone="sender.phone" :name="sender.name" />
        </div>
    </div>
</template>
