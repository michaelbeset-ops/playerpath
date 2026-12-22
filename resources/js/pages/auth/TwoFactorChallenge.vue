<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { LoaderCircle } from 'lucide-vue-next';
import { ref } from 'vue';

/** De tweede stap van het inloggen: een code uit de app, of een herstelcode. */
const herstel = ref(false);
const form = useForm({ code: '', recovery_code: '' });

const wissel = () => {
    herstel.value = !herstel.value;
    form.reset();
    form.clearErrors();
};

const submit = () =>
    form
        .transform((data) => (herstel.value ? { recovery_code: data.recovery_code.trim() } : { code: data.code.replace(/\s/g, '') }))
        .post(route('two-factor.login.store'), { onError: () => form.reset() });
</script>

<template>
    <AuthLayout title="Nog één stap" :description="herstel ? 'Vul een van je herstelcodes in.' : 'Vul de zes cijfers in uit de app op je telefoon.'">
        <Head title="Tweestapsverificatie" />

        <form class="space-y-6" @submit.prevent="submit">
            <div v-if="!herstel" class="grid gap-2">
                <Label for="code">Code</Label>
                <Input
                    id="code"
                    v-model="form.code"
                    class="tabular h-12 text-center text-xl tracking-[0.3em]"
                    inputmode="numeric"
                    autocomplete="one-time-code"
                    maxlength="7"
                    required
                    autofocus
                />
                <InputError :message="form.errors.code" />
            </div>
            <div v-else class="grid gap-2">
                <Label for="recovery_code">Herstelcode</Label>
                <Input id="recovery_code" v-model="form.recovery_code" class="h-12 font-mono" autocomplete="off" required autofocus />
                <InputError :message="form.errors.recovery_code" />
            </div>

            <Button type="submit" class="h-11 w-full" :disabled="form.processing">
                <LoaderCircle v-if="form.processing" class="size-4 animate-spin" />
                Inloggen
            </Button>

            <button
                type="button"
                class="mx-auto flex min-h-11 items-center text-sm text-muted-foreground underline underline-offset-4 hover:text-foreground"
                @click="wissel"
            >
                {{ herstel ? 'Toch de code uit de app gebruiken' : 'Telefoon niet bij de hand? Gebruik een herstelcode' }}
            </button>
        </form>
    </AuthLayout>
</template>
