import { watch } from 'vue';

const minuten = (tijd: string) => Number(tijd.slice(0, 2)) * 60 + Number(tijd.slice(3, 5));

/** De eindtijd schuift mee met de begintijd, zodat de duur gelijk blijft. */
export const eindtijdSchuiftMee = (form: { starts_at: string; ends_at: string }) =>
    watch(
        () => form.starts_at,
        (nieuw, oud) => {
            if (!nieuw || !oud || !form.ends_at) return;
            const eind = minuten(nieuw) + minuten(form.ends_at) - minuten(oud);
            if (eind <= minuten(nieuw) || eind >= 24 * 60) return;
            form.ends_at = String(Math.floor(eind / 60)).padStart(2, '0') + ':' + String(eind % 60).padStart(2, '0');
        },
    );
