/*
 | De app uit de App Store en de Play Store (map mobiel/).
 |
 | Die app is een schil om dezelfde site. Twee dingen werken daarin anders
 | dan in een browser, en daar is dit bestand voor:
 |
 | 1. **Downloaden bestaat niet.** De webview van iOS en Android doet niets
 |    met een bestand dat de server als download terugstuurt, en ook niets met
 |    een <a download> naar een blob. Zonder dit bestand zou "Opslaan" bij de
 |    spelerskaart zeggen dat het gelukt is terwijl er niets gebeurde, en een
 |    overzicht exporteren stil mislukken.
 | 2. **Het deelmenu van de telefoon** is in de app wél betrouwbaar, via de
 |    plug-ins Filesystem en Share. Daar zit ook "Bewaar afbeelding" en
 |    "Bewaar in Bestanden" in, dus opslaan en delen worden één weg.
 |
 | De plug-ins komen van de schil zelf (window.Capacitor.Plugins); de site
 | bundelt er niets van. In een gewone browser doet dit bestand niets.
 */

type CapacitorPlugin = Record<string, (opties?: unknown) => Promise<unknown>>;

type CapacitorVenster = Window & {
    Capacitor?: {
        isNativePlatform?: () => boolean;
        Plugins?: Record<string, CapacitorPlugin | undefined>;
    };
};

const venster = () => (typeof window === 'undefined' ? undefined : (window as CapacitorVenster));

/** Draait dit in de app uit de App Store of Play Store? */
export function inAppSchil(): boolean {
    const w = venster();

    if (!w) {
        return false;
    }

    return w.Capacitor?.isNativePlatform?.() === true || /PlayerPathApp/.test(w.navigator.userAgent);
}

const plugin = (naam: string): CapacitorPlugin | undefined => venster()?.Capacitor?.Plugins?.[naam];

/** Kan de app een bestand bewaren en delen? (Een oude versie van de app kan het nog niet.) */
export function kanBestandDelen(): boolean {
    return inAppSchil() && plugin('Filesystem') !== undefined && plugin('Share') !== undefined;
}

export type AppDeelUitkomst = 'gedeeld' | 'geannuleerd' | 'mislukt';

const naarBase64 = async (blob: Blob): Promise<string> => {
    // In stukken, want String.fromCharCode met miljoenen argumenten tegelijk
    // loopt vast op een grote PDF of foto.
    const bytes = new Uint8Array(await blob.arrayBuffer());
    let tekst = '';

    for (let i = 0; i < bytes.length; i += 0x8000) {
        tekst += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
    }

    return btoa(tekst);
};

/** Alleen letters, cijfers, streepjes en één extensie: het wordt een bestandsnaam op de telefoon. */
const veiligeNaam = (naam: string) =>
    naam
        .replace(/[^A-Za-z0-9._-]+/g, '-')
        .replace(/^[.-]+/, '')
        .slice(0, 120) || 'bestand';

/**
 * Een bestand in de app bewaren en het deelmenu van de telefoon openen.
 * Het bestand komt in de tijdelijke map van de app; de telefoon ruimt die
 * zelf op.
 */
export async function deelBestandInApp(blob: Blob, naam: string, opties: { titel?: string; tekst?: string } = {}): Promise<AppDeelUitkomst> {
    const filesystem = plugin('Filesystem');
    const share = plugin('Share');

    if (!filesystem || !share) {
        return 'mislukt';
    }

    let uri: string;

    try {
        const opgeslagen = (await filesystem.writeFile({
            path: veiligeNaam(naam),
            data: await naarBase64(blob),
            directory: 'CACHE',
        })) as { uri: string };
        uri = opgeslagen.uri;
    } catch {
        return 'mislukt';
    }

    try {
        await share.share({ title: opties.titel, text: opties.tekst, files: [uri], dialogTitle: opties.titel });

        return 'gedeeld';
    } catch (e) {
        // Wegklikken van het deelmenu is geen fout; de plug-in meldt het wel zo.
        return /cancel/i.test(String((e as Error)?.message ?? e)) ? 'geannuleerd' : 'mislukt';
    }
}

/** Een link delen via het deelmenu van de telefoon. */
export async function deelLinkInApp(url: string, opties: { titel?: string; tekst?: string } = {}): Promise<AppDeelUitkomst> {
    const share = plugin('Share');

    if (!share) {
        return 'mislukt';
    }

    try {
        await share.share({ title: opties.titel, text: opties.tekst, url, dialogTitle: opties.titel });

        return 'gedeeld';
    } catch (e) {
        return /cancel/i.test(String((e as Error)?.message ?? e)) ? 'geannuleerd' : 'mislukt';
    }
}

/**
 * De adressen die de server als download terugstuurt (`ExportWriter::download`).
 * Staat er een download bij, zet hem hier ook neer: anders gebeurt er in de
 * app niets als iemand erop tikt.
 */
const DOWNLOADS = [/^\/exports\/[^/]+$/, /^\/players\/\d+\/gegevens$/, /^\/facturen\/\d+$/, /^\/beelden\/\d+\/download$/];

const bestandsnaamUit = (kop: string | null, terugval: string) => {
    const utf8 = kop?.match(/filename\*=UTF-8''([^;]+)/i)?.[1];
    const gewoon = kop?.match(/filename="?([^";]+)"?/i)?.[1];

    try {
        return utf8 ? decodeURIComponent(utf8) : (gewoon ?? terugval);
    } catch {
        return gewoon ?? terugval;
    }
};

async function haalEnDeel(url: URL): Promise<void> {
    const antwoord = await fetch(url.toString(), { credentials: 'same-origin', headers: { Accept: '*/*' } });

    if (!antwoord.ok) {
        throw new Error(`Download mislukt (${antwoord.status})`);
    }

    const naam = bestandsnaamUit(antwoord.headers.get('Content-Disposition'), url.pathname.split('/').pop() ?? 'bestand');
    const uitkomst = await deelBestandInApp(await antwoord.blob(), naam, { titel: naam });

    if (uitkomst === 'mislukt') {
        throw new Error('Delen mislukt');
    }
}

/**
 * Eén keer bij het opstarten: in de app gaan downloads via het deelmenu in
 * plaats van via een navigatie die de webview niet afhandelt. Doet niets in
 * een gewone browser, en ook niets in een oude app zonder de plug-ins.
 */
export function vangDownloadsInApp(): void {
    if (!kanBestandDelen()) {
        return;
    }

    document.addEventListener(
        'click',
        (event) => {
            if (event.defaultPrevented || event.button !== 0) {
                return;
            }

            const link = (event.target as Element | null)?.closest?.('a[href]');

            if (!(link instanceof HTMLAnchorElement)) {
                return;
            }

            const url = new URL(link.href, location.href);

            if (url.origin !== location.origin || !DOWNLOADS.some((patroon) => patroon.test(url.pathname))) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();

            haalEnDeel(url).catch(() => {
                window.alert('Het bestand kon niet worden geopend. Probeer het nog eens, of download het op een computer.');
            });
        },
        true,
    );
}
