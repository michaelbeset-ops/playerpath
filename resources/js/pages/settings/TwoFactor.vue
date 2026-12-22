<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import SettingsCard from '@/components/SettingsCard.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Check, Copy, KeyRound, Smartphone } from 'lucide-vue-next';
import QRCode from 'qrcode';
import { ref, watch } from 'vue';

/**
 * Tweestapsverificatie aanzetten, de herstelcodes bekijken, of hem uitzetten.
 *
 * Aanzetten gaat in twee stappen: scannen, en dan een code intypen. Pas na die
 * code geldt hij, zodat niemand zichzelf buitensluit met een QR-code die niet
 * goed was gescand.
 */
const props = defineProps<{
    enabled: boolean;
    /** Alleen tijdens het instellen. */
    setup: { url: string; secret: string } | null;
    recoveryCodes: string[];
}>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Beveiliging', href: '/settings/password' },
    { title: 'Tweestapsverificatie', href: '/settings/tweestaps' },
];

const qr = ref<string | null>(null);
watch(
    () => props.setup?.url,
    async (url) => (qr.value = url ? await QRCode.toDataURL(url, { width: 440, margin: 1 }) : null),
    { immediate: true },
);

const bezig = ref(false);
const opties = { preserveScroll: true, onStart: () => (bezig.value = true), onFinish: () => (bezig.value = false) };

const starten = () => router.post(route('two-factor.store'), {}, opties);
const nieuweCodes = () => router.post(route('two-factor.codes'), {}, opties);
const uitzetten = () => router.delete(route('two-factor.destroy'), opties);

const form = useForm({ code: '' });
const bevestigen = () => form.post(route('two-factor.activate'), { preserveScroll: true, onFinish: () => form.reset() });

const gekopieerd = ref(false);
const kopieer = async () => {
    await navigator.clipboard.writeText(props.recoveryCodes.join('\n'));
    gekopieerd.value = true;
    setTimeout(() => (gekopieerd.value = false), 2000);
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Tweestapsverificatie" />

        <SettingsLayout>
            <!-- Uit: één knop -->
            <SettingsCard
                v-if="!enabled && !setup"
                title="Tweestapsverificatie"
                description="Bij het inloggen vragen we naast je wachtwoord om een code uit een app op je telefoon."
                :icon="Smartphone"
            >
                <p class="text-sm text-muted-foreground">
                    Je hebt een app nodig die codes maakt, zoals Google Authenticator, Microsoft Authenticator of de wachtwoorden-app van je telefoon.
                </p>
                <Button class="mt-4 h-11 px-5" :disabled="bezig" @click="starten">Aanzetten</Button>
            </SettingsCard>

            <!-- Bezig met instellen -->
            <SettingsCard v-else-if="setup" title="Koppel je telefoon" description="Twee stappen, daarna staat het aan." :icon="Smartphone">
                <ol class="space-y-6">
                    <li>
                        <p class="text-sm font-medium">1. Scan deze code met de app</p>
                        <img v-if="qr" :src="qr" alt="QR-code voor je authenticator-app" class="mt-3 size-52 rounded-lg border border-border" />
                        <p class="mt-3 text-sm text-muted-foreground">Zit je op je telefoon? Typ deze sleutel dan over in de app:</p>
                        <p class="mt-1 select-all break-all rounded-lg bg-secondary px-3 py-2 font-mono text-sm">{{ setup.secret }}</p>
                    </li>
                    <li>
                        <form class="space-y-4" @submit.prevent="bevestigen">
                            <div class="grid gap-2">
                                <Label for="code">2. Typ de zes cijfers uit de app</Label>
                                <Input
                                    id="code"
                                    v-model="form.code"
                                    class="tabular h-11 max-w-48 text-lg tracking-widest"
                                    inputmode="numeric"
                                    autocomplete="one-time-code"
                                    maxlength="7"
                                    placeholder="123456"
                                />
                                <InputError :message="form.errors.code" />
                            </div>
                            <div class="flex flex-wrap gap-3">
                                <Button class="h-11 px-5" :disabled="form.processing || !form.code">Bevestigen</Button>
                                <Button type="button" variant="ghost" class="h-11" :disabled="bezig" @click="uitzetten">Annuleren</Button>
                            </div>
                        </form>
                    </li>
                </ol>
            </SettingsCard>

            <template v-else>
                <SettingsCard
                    title="Herstelcodes"
                    description="Telefoon kwijt? Met een van deze codes kom je er toch in. Elke code werkt één keer."
                    :icon="KeyRound"
                >
                    <ul class="grid gap-x-6 gap-y-1 rounded-lg bg-secondary px-4 py-3 font-mono text-sm sm:grid-cols-2">
                        <li v-for="code in recoveryCodes" :key="code" class="break-all">{{ code }}</li>
                    </ul>
                    <p class="mt-3 text-sm text-muted-foreground">Bewaar ze ergens anders dan op je telefoon, bijvoorbeeld op papier.</p>
                    <div class="mt-4 flex flex-wrap gap-3">
                        <Button class="h-11 px-5" @click="kopieer">
                            <component :is="gekopieerd ? Check : Copy" class="size-4" />
                            {{ gekopieerd ? 'Gekopieerd' : 'Kopiëren' }}
                        </Button>
                        <Button variant="outline" class="h-11" :disabled="bezig" @click="nieuweCodes">Nieuwe codes maken</Button>
                    </div>
                </SettingsCard>

                <SettingsCard title="Uitzetten" description="Dan is je wachtwoord weer genoeg om in te loggen." :icon="Smartphone" tone="danger">
                    <Button variant="destructive" class="h-11 px-5" :disabled="bezig" @click="uitzetten">Tweestapsverificatie uitzetten</Button>
                </SettingsCard>
            </template>
        </SettingsLayout>
    </AppLayout>
</template>
