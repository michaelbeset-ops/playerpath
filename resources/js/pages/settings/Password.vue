<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import SettingsCard from '@/components/SettingsCard.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { TransitionRoot } from '@headlessui/vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Check, ChevronRight, KeyRound, LogOut, Smartphone } from 'lucide-vue-next';
import { ref } from 'vue';

import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { type BreadcrumbItem } from '@/types';

defineProps<{ twoFactorEnabled: boolean }>();

const breadcrumbItems: BreadcrumbItem[] = [
    { title: 'Instellingen', href: '/settings/profile' },
    { title: 'Beveiliging', href: '/settings/password' },
];

const passwordInput = ref<HTMLInputElement>();
const currentPasswordInput = ref<HTMLInputElement>();

const form = useForm({
    current_password: '',
    password: '',
    password_confirmation: '',
});

const updatePassword = () => {
    form.put(route('password.settings.update'), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
        onError: (errors: any) => {
            if (errors.password) {
                form.reset('password', 'password_confirmation');
                if (passwordInput.value instanceof HTMLInputElement) {
                    passwordInput.value.focus();
                }
            }

            if (errors.current_password) {
                form.reset('current_password');
                if (currentPasswordInput.value instanceof HTMLInputElement) {
                    currentPasswordInput.value.focus();
                }
            }
        },
    });
};

const apparaten = useForm({ sessions_password: '' });
const logUit = () =>
    apparaten.post(route('sessions.destroy'), {
        preserveScroll: true,
        onFinish: () => apparaten.reset(),
    });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbItems">
        <Head title="Beveiliging" />

        <SettingsLayout>
            <SettingsCard title="Wachtwoord wijzigen" description="Kies een lang wachtwoord dat je nergens anders gebruikt." :icon="KeyRound">
                <form class="space-y-5" @submit.prevent="updatePassword">
                    <div class="grid gap-2">
                        <Label for="current_password">Huidig wachtwoord</Label>
                        <Input
                            id="current_password"
                            ref="currentPasswordInput"
                            v-model="form.current_password"
                            type="password"
                            class="h-11"
                            autocomplete="current-password"
                        />
                        <InputError :message="form.errors.current_password" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="password">Nieuw wachtwoord</Label>
                        <Input id="password" ref="passwordInput" v-model="form.password" type="password" class="h-11" autocomplete="new-password" />
                        <p class="text-xs text-muted-foreground">Minstens 10 tekens, met letters en cijfers.</p>
                        <InputError :message="form.errors.password" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="password_confirmation">Nog een keer</Label>
                        <Input
                            id="password_confirmation"
                            v-model="form.password_confirmation"
                            type="password"
                            class="h-11"
                            autocomplete="new-password"
                        />
                        <InputError :message="form.errors.password_confirmation" />
                    </div>

                    <div class="flex items-center gap-4">
                        <Button class="h-11 px-5" :disabled="form.processing">Wachtwoord opslaan</Button>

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

            <SettingsCard
                title="Tweestapsverificatie"
                description="Naast je wachtwoord een code uit een app op je telefoon. Wie je wachtwoord kent, komt er dan nog niet in."
                :icon="Smartphone"
            >
                <Link
                    :href="route('two-factor.show')"
                    class="flex min-h-11 items-center justify-between gap-3 rounded-lg border border-border px-4 py-2 text-sm font-medium transition hover:border-primary"
                >
                    <span :class="twoFactorEnabled ? 'text-primary' : ''">{{ twoFactorEnabled ? 'Staat aan' : 'Staat uit, nu aanzetten' }}</span>
                    <ChevronRight class="size-4 shrink-0 text-muted-foreground" />
                </Link>
            </SettingsCard>

            <SettingsCard
                title="Andere apparaten uitloggen"
                description="Telefoon kwijt, of ergens ingelogd gebleven? Hier blijf je ingelogd, overal anders niet."
                :icon="LogOut"
            >
                <form class="space-y-4" @submit.prevent="logUit">
                    <div class="grid gap-2">
                        <Label for="sessions_password">Je wachtwoord</Label>
                        <Input
                            id="sessions_password"
                            v-model="apparaten.sessions_password"
                            type="password"
                            class="h-11"
                            autocomplete="current-password"
                        />
                        <InputError :message="apparaten.errors.sessions_password" />
                    </div>
                    <Button variant="outline" class="h-11 px-5" :disabled="apparaten.processing || !apparaten.sessions_password">
                        Overal anders uitloggen
                    </Button>
                </form>
            </SettingsCard>
        </SettingsLayout>
    </AppLayout>
</template>
