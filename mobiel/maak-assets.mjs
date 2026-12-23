/*
 | Bouwt de bronplaatjes voor @capacitor/assets uit het merkteken van
 | PlayerPath (public/brand/mark-256.png), net als `php artisan
 | playerpath:icons` de iconen van de webapp daaruit schaalt: niet nagetekend.
 |
 | Het merkteken is een donkere tegel met afgeronde hoeken. Een app-icoon mag
 | geen doorzichtige hoeken hebben (Apple rondt zelf af), dus de tegel komt op
 | een vlak in precies dezelfde kleur te staan.
 |
 | LET OP: de bron is 256 pixels. De App Store wil 1024, en opgeschaald blijft
 | het wat zacht. Met een merkteken van 1024 (of een SVG) wordt het scherp:
 | vervang dan BRON en draai `npm run assets` opnieuw.
 |
 |   cd mobiel && npm run assets
 */
import fs from 'node:fs';
import path from 'node:path';
import sharp from 'sharp';

const WORTEL = path.join(import.meta.dirname, '..');
const BRON = path.join(WORTEL, 'public', 'brand', 'mark-256.png');
const LOGO_DONKER = path.join(WORTEL, 'public', 'brand', 'logo-donker.png');
const UIT = path.join(import.meta.dirname, 'assets');

// De kleur van de tegel zelf (gemeten in mark-256.png), en die van de balk
// bovenin de app (--topbar) voor het opstartscherm.
const TEGEL = '#0B1220';
const BALK = '#111A2E';

fs.mkdirSync(UIT, { recursive: true });

const merk = (maat) =>
    sharp(BRON).resize(maat, maat, { kernel: 'lanczos3' }).sharpen({ sigma: 0.8 }).png().toBuffer();

const vlak = (maat, kleur) =>
    sharp({ create: { width: maat, height: maat, channels: 4, background: kleur } }).png();

async function icoon() {
    const maat = 1024;

    // iOS en de store: de tegel vult het hele vlak, de hoeken in tegelkleur.
    await vlak(maat, TEGEL)
        .composite([{ input: await merk(maat), gravity: 'center' }])
        .flatten({ background: TEGEL })
        .toFile(path.join(UIT, 'icon.png'));

    // Android knipt zelf een vorm uit de voorgrond; het merk moet binnen de
    // veilige cirkel van 66% blijven, dus kleiner en zonder eigen tegel.
    await sharp({ create: { width: maat, height: maat, channels: 4, background: { r: 0, g: 0, b: 0, alpha: 0 } } })
        .composite([{ input: await merk(Math.round(maat * 0.62)), gravity: 'center' }])
        .png()
        .toFile(path.join(UIT, 'icon-foreground.png'));

    await vlak(maat, TEGEL).toFile(path.join(UIT, 'icon-background.png'));
}

/** Het opstartscherm: het hele logo (witte letters) op de donkere balkkleur. */
async function splash() {
    const maat = 2732;
    const logo = await sharp(LOGO_DONKER).resize({ width: Math.round(maat * 0.32) }).png().toBuffer();

    for (const naam of ['splash.png', 'splash-dark.png']) {
        await vlak(maat, BALK)
            .composite([{ input: logo, gravity: 'center' }])
            .toFile(path.join(UIT, naam));
    }
}

await icoon();
await splash();
console.log('Bronplaatjes staan in mobiel/assets/. Draai nu: npx capacitor-assets generate (of npm run assets).');
