import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * Welke functies deze school heeft, in de browser.
 *
 * Dezelfde stand als de server (App\Support\Features\Features::map()), gedeeld
 * via HandleInertiaRequests. De server blijft de poort: een route achter
 * `feature:ontwikkeling` geeft een 404, hoe de knop er ook uitziet. Dit is er
 * zodat er geen knop staat die naar die 404 wijst.
 *
 * Vooral voor de ontwikkelingslaag: rapporten, de spelerskaart, doelen en
 * voortgang. Dat is de uitbreiding Spelerskaarten en zit niet in de basis; een
 * school met alleen de basis hoort er nergens over te struikelen.
 *
 * Ontbreekt de stand (geen school, zoals in het platformbeheer), dan geldt
 * "aan", net als Feature::defaultEnabled() aan de serverkant.
 */
export function useFeatures() {
    const page = usePage<SharedData>();

    const heeft = (feature: string): boolean => page.props.features?.[feature] !== false;

    /** Rapporten, spelerskaart, doelen en voortgang: de uitbreiding Spelerskaarten. */
    const ontwikkeling = computed(() => heeft('ontwikkeling'));

    return { heeft, ontwikkeling };
}
