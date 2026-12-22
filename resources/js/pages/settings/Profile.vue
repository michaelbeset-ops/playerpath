<script setup lang="ts">
import { TransitionRoot } from '@headlessui/vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { Camera, Check, ShieldAlert, UserRound } from 'lucide-vue-next';
import { computed } from 'vue';

import DeleteUser from '@/components/DeleteUser.vue';
import InputError from '@/components/InputError.vue';
import PhotoUpload from '@/components/PhotoUpload.vue';
import SettingsCard from '@/components/SettingsCard.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { type BreadcrumbItem, type SharedData, type User } from '@/types';

defineProps<{
    /** Een nieuw e-mailadres dat nog bevestigd moet worden. */
    pendingEmail: string | null;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Instellingen', href: '/settings/profile' }];

const page = usePage<SharedData>();
const user = page.props.auth.user as User;

const form = useForm({
    name: user.name,
    email: user.email,
    current_password: '',
});

// Bij een ander adres vragen we om het wachtwoord: daarmee log je voortaan in.
const anderAdres = computed(() => form.email.trim().toLowerCase() !== (user.email ?? ''));

const submit = () => {
    form.patch(route('profile.update'), {
        preserveScroll: true,
        // Het oude adres geldt nog; het nieuwe staat in de melding eronder.
        onSuccess: () => {
            form.email = user.email;
            form.reset('current_password');
        },
    });
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Instellingen" />

        <SettingsLayout>
            <!-- De foto eerst: dat is wat op de kaart en in de balk staat, en
                 het is de instelling die mensen het vaakst komen doen. -->
            <SettingsCard title="Je foto" description="Staat in de balk bovenin en bij je naam." :icon="Camera">
                <PhotoUpload :name="user.name" :photo="user.photo_url ?? null" :action="'/users/' + user.id + '/photo'" />
            </SettingsCard>

            <SettingsCard title="Je gegevens" description="Je naam en het e-mailadres waarmee je inlogt." :icon="UserRound">
                <form class="space-y-5" @submit.prevent="submit">
                    <div class="grid gap-2">
                        <Label for="name">Naam</Label>
                        <Input id="name" v-model="form.name" class="h-11" required autocomplete="name" placeholder="Voor- en achternaam" />
                        <InputError :message="form.errors.name" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="email">E-mailadres</Label>
                        <Input
                            id="email"
                            v-model="form.email"
                            type="email"
                            class="h-11"
                            required
                            autocomplete="username"
                            placeholder="naam@voorbeeld.nl"
                        />
                        <InputError :message="form.errors.email" />
                    </div>

                    <div v-if="anderAdres" class="grid gap-2">
                        <Label for="current_password">Je wachtwoord</Label>
                        <Input id="current_password" v-model="form.current_password" type="password" class="h-11" autocomplete="current-password" />
                        <p class="text-xs text-muted-foreground">
                            We sturen een link naar je nieuwe adres. Tot je daarop klikt log je in met het oude.
                        </p>
                        <InputError :message="form.errors.current_password" />
                    </div>

                    <div v-if="pendingEmail" class="rounded-lg bg-secondary px-3 py-2 text-sm">
                        <p class="break-words">
                            <strong class="font-medium">{{ pendingEmail }}</strong> wacht op bevestiging. Klik op de link in de mail.
                        </p>
                        <Link
                            :href="route('profile.email.cancel')"
                            method="delete"
                            as="button"
                            type="button"
                            preserve-scroll
                            class="inline-flex min-h-11 items-center font-medium text-primary underline underline-offset-4"
                        >
                            Toch niet wijzigen
                        </Link>
                    </div>

                    <div class="flex items-center gap-4">
                        <Button class="h-11 px-5" :disabled="form.processing">Opslaan</Button>

                        <TransitionRoot
                            :show="form.recentlySuccessful"
                            enter="transition ease-in-out"
                            enter-from="opacity-0"
                            leave="transition ease-in-out"
                            leave-to="opacity-0"
                        >
                            <p class="flex items-center gap-1.5 text-sm font-medium text-primary">
                                <Check class="size-4" />
                                Opgeslagen
                            </p>
                        </TransitionRoot>
                    </div>
                </form>
            </SettingsCard>

            <SettingsCard title="Account verwijderen" :icon="ShieldAlert" tone="danger">
                <DeleteUser />
            </SettingsCard>
        </SettingsLayout>
    </AppLayout>
</template>
