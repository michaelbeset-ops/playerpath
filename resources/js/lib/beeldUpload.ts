/**
 * Foto's en video's voor een klant versturen.
 *
 * Een foto wordt eerst op de telefoon verkleind: dat scheelt een halve minuut
 * wachten langs het veld. Een video gaat in stukken; valt de verbinding even
 * weg, dan gaat hij verder waar hij was.
 */
const xsrf = () => decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');

const ZIJDE = 1600;
const POGINGEN = 5;

class UploadFout extends Error {}

async function stuur(url: string, body: FormData | null = null): Promise<Record<string, number>> {
    const antwoord = await fetch(url, {
        method: 'POST',
        body: body ?? new FormData(),
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest' },
    });

    if (antwoord.ok) return antwoord.json();

    const fout = await antwoord.json().catch(() => null);
    const eerste = fout?.errors ? (Object.values(fout.errors)[0] as string[])[0] : null;

    if (antwoord.status === 422) throw new UploadFout(eerste ?? 'Dit bestand kunnen we niet gebruiken.');
    if (antwoord.status === 419 || antwoord.status === 401) throw new UploadFout('Je bent uitgelogd. Ververs de pagina en log opnieuw in.');
    if (antwoord.status === 403 || antwoord.status === 404) throw new UploadFout('Dit kan niet meer. Ververs de pagina.');

    throw new Error('Status ' + antwoord.status);
}

const wacht = (ms: number) => new Promise((klaar) => setTimeout(klaar, ms));

/** Een hapering op het veld is geen fout: een paar keer proberen, telkens iets later. */
async function volhoudend<T>(werk: () => Promise<T>): Promise<T> {
    for (let poging = 1; ; poging++) {
        try {
            return await werk();
        } catch (e) {
            if (e instanceof UploadFout || poging >= POGINGEN) throw e;
            await wacht(poging * 1500);
        }
    }
}

async function verklein(bestand: File): Promise<Blob> {
    try {
        const beeld = await createImageBitmap(bestand, { imageOrientation: 'from-image' });
        const schaal = Math.min(1, ZIJDE / Math.max(beeld.width, beeld.height));
        const vlak = document.createElement('canvas');
        vlak.width = Math.round(beeld.width * schaal);
        vlak.height = Math.round(beeld.height * schaal);
        vlak.getContext('2d')!.drawImage(beeld, 0, 0, vlak.width, vlak.height);

        for (const kwaliteit of [0.85, 0.7, 0.5]) {
            const uit = await new Promise<Blob | null>((klaar) => vlak.toBlob(klaar, 'image/jpeg', kwaliteit));
            if (uit && (uit.size < 900 * 1024 || kwaliteit === 0.5)) return uit;
        }
    } catch {
        // Kan de telefoon hem niet openen, dan zegt de server wat er mis is.
    }

    return bestand;
}

export async function verstuurBeeld(speler: number, bestand: File, bijschrift: string, voortgang: (deel: number) => void): Promise<void> {
    const video = bestand.type.startsWith('video/') || /\.(mp4|m4v|mov|webm)$/i.test(bestand.name);
    const start = new FormData();
    start.set('kind', video ? 'video' : 'photo');
    if (bijschrift.trim()) start.set('caption', bijschrift.trim());

    if (!video) {
        start.set('file', await verklein(bestand), 'foto.jpg');
        // Niet herhalen: een antwoord dat wegvalt zou de foto dubbel plaatsen.
        await stuur(`/players/${speler}/beelden`, start);
        voortgang(1);
        return;
    }

    start.set('size', String(bestand.size));
    const { id, chunk } = await stuur(`/players/${speler}/beelden`, start);

    let binnen = 0;
    while (binnen < bestand.size) {
        const deel = new FormData();
        deel.set('offset', String(binnen));
        deel.set('chunk', bestand.slice(binnen, binnen + chunk), 'deel');

        // De server zegt hoeveel hij heeft; daar gaan we verder.
        const { received } = await volhoudend(() => stuur(`/beelden/${id}/deel`, deel));
        binnen = received;
        voortgang(binnen / bestand.size);
    }

    await volhoudend(() => stuur(`/beelden/${id}/klaar`));
}

export const uploadMelding = (e: unknown): string =>
    e instanceof UploadFout ? e.message : 'Het versturen lukte niet. Controleer je verbinding en probeer het nog eens.';
