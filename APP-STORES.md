# PlayerPath in de App Store (en later de Play Store)

PlayerPath draait op de server. De app in de stores is daaromheen een
**schil**: een venster zonder adresbalk, met het PlayerPath-icoon op het
beginscherm, dat `app.playerpath.nl` laadt. De schil staat in
[`mobiel/`](mobiel) en is gemaakt met Capacitor: één project voor iOS en
Android.

Waarom een schil: de pagina's worden op de server gemaakt (Laravel +
Inertia) en vallen niet in een telefoon te bundelen. Zo is er één versie om
te onderhouden, en een deploy is meteen in de app zichtbaar zonder nieuwe
inzending.

---

## Wat er klaarstaat

| Onderdeel | Waar |
|---|---|
| De schil | `mobiel/capacitor.config.ts` (laadt `https://app.playerpath.nl`) |
| iOS-project | `mobiel/ios/` |
| Android-project | `mobiel/android/` |
| Icoon en opstartscherm | `mobiel/assets/`, gemaakt uit `public/brand/mark-256.png` met `mobiel/maak-assets.mjs` |
| Rechten (camera, foto's) | `Info.plist` en `AndroidManifest.xml`, met Nederlandse uitleg |
| Offline-scherm | `mobiel/www/index.html`, via `server.errorPath`; gaat vanzelf terug als de server er gewoon is |
| Downloads en delen in de app | `resources/js/lib/appSchil.ts`: overzichten, inzageverzoek en de spelerskaart gaan via het deelmenu van de telefoon (plug-ins Filesystem en Share) |
| Ingelogd blijven | "onthoud mij" staat in de app standaard aan (`Login.vue`) |
| Geen back-up van de sessie (Android) | `AndroidManifest.xml` + `res/xml/data_extraction_rules.xml` |
| Controle bij elke wijziging aan `mobiel/` | `.github/workflows/app-check.yml`: compileert iOS (simulator, zonder ondertekenen) en Android |
| De app herkent zichzelf | user agent `PlayerPathApp` → klasse `pp-app` (`app.blade.php`, `useAppMode.ts`): menu onderin, geen "zet op je beginscherm" |
| iOS bouwen in de cloud | `codemagic.yaml` |

De app-id is **`nl.playerpath.app`** (iOS-bundel en Android-pakket). Die ligt
vast na de eerste inzending.

---

## iOS bouwen in de cloud (Codemagic)

Een iOS-app bouwen kan alleen op een Mac; Codemagic doet dat in de cloud en
zet de build in **TestFlight**. Indienen voor de App Store doe je daarna zelf
in App Store Connect.

### Eenmalig

1. **Apple Developer Program**, als *Individual* (eenmanszaak; je eigen naam
   staat dan als ontwikkelaar in de store). $99 per jaar.
2. **Bundel-id registreren.** developer.apple.com → Certificates, Identifiers
   & Profiles → Identifiers → **+** → App IDs → App. Beschrijving
   `PlayerPath`, Bundle ID *Explicit* `nl.playerpath.app`. Geen extra
   capabilities.
3. **App aanmaken in App Store Connect.** Apps → **+** → New App: iOS, naam
   `PlayerPath`, taal Nederlands, de bundel-id uit stap 2, SKU `playerpath`.
4. **Codemagic** (eenmalig per team, geldt ook voor B-Organized):
   API-sleutel uit App Store Connect (Users and Access → Integrations → App
   Store Connect API, toegang App Manager) als integratie met de naam
   **`Apple`**, en de groep **`apple_signing`** met de geheime variabele
   `CERTIFICATE_PRIVATE_KEY`. De stappen staan uitgeschreven in
   `docs/app-stores.md` van B-Organized; het is precies hetzelfde.
5. **Deze repo toevoegen in Codemagic** en kiezen voor `codemagic.yaml`.

### Een build maken

Codemagic → PlayerPath → **Start new build** → *iOS naar TestFlight*. Na een
kwartier staat hij onder TestFlight; installeer de app **TestFlight** op je
iPhone en voeg jezelf toe als interne tester. Het buildnummer telt vanzelf op.

### Eerst testen op je eigen iPhone

De schil is nog nooit op een echt toestel gedraaid. Loop dit na in de
TestFlight-versie voordat je indient:

- de donkere balk bovenin staat onder de statusbalk, niet erachter;
- de tabbalk onderin staat boven de streep van de iPhone;
- inloggen, en na het sluiten en opnieuw openen ben je nog ingelogd;
- een profielfoto maken met de camera én kiezen uit je foto's;
- de spelerskaart delen als afbeelding: het deelmenu van de iPhone opent, met
  WhatsApp, Snapchat en "Bewaar afbeelding";
- "Opslaan als afbeelding" en "Naar Snapchat" openen hetzelfde deelmenu;
- als eigenaar een overzicht downloaden (Excel): het deelmenu opent met
  "Bewaar in Bestanden";
- "Stuur de link naar je kind" opent het deelmenu met de link;
- na het sluiten en de volgende dag opnieuw openen ben je nog ingelogd;
- een link naar een andere website opent in Safari, niet in de app;
- vliegtuigmodus aan en de app opnieuw openen: je krijgt het scherm "Geen
  verbinding"; vliegtuigmodus uit en "Opnieuw proberen": je bent terug.

Staat de balk bovenin of onderin verkeerd, dan zit het in `ios.contentInset`
in `capacitor.config.ts`.

---

## Indienen in App Store Connect

**Privacyverklaring (verplicht):** `https://playerpath.nl/privacy`. Die gaat
nu vooral over de website en noemt de app in één alinea. Aan te raden: een
korte alinea erbij over wat de app zelf vastlegt (account, foto's die je zelf
toevoegt, rapporten) en hoe je je account verwijdert.

**Account verwijderen (verplicht, want ouders maken bij het inschrijven een
account aan):** bestaat al, Instellingen → Profiel → Account verwijderen.
Noem dat in het opmerkingenveld voor de beoordelaar.

**Testaccount voor de beoordelaar (verplicht):** Apple logt in om de app te
bekijken. Gebruik de demoschool (Keepersschool MvD) met een eigenaaraccount,
zodat de beoordelaar het dashboard, rapporten en de spelerskaart ziet. Een
ouderaccount erbij kan met
`php artisan playerpath:test-ouder {school-slug} --email=… --wachtwoord=…`.
Zet beide in het inzendformulier. Zonder werkend account wordt de app
geweigerd.

**Schermafbeeldingen:** de app werkt ook op de iPad (de kind-link gaat vaak
naar een tablet), dus Apple vraagt er voor iPhone én iPad. Maak ze in de
TestFlight-versie: dashboard, spelerskaart, rapport invullen, agenda,
voortgang. Gebruik de demoschool, nooit een echt kind.

**App Privacy (vragenlijst):** gegevens die aan de gebruiker gekoppeld zijn,
voor de werking van de app, niet voor tracking:

| Gegeven | Waarvoor |
|---|---|
| Naam en e-mailadres | account en inloggen |
| Foto's | profielfoto op de spelerskaart, alleen als je die zelf toevoegt |
| Overige gebruikersinhoud | rapporten, aanwezigheid, berichten |
| Aankoopgeschiedenis / betalingen | inschrijvingen en rekeningen (zodra betalen aanstaat) |

Geen tracking, geen advertenties, gegevens worden niet verkocht.

**Categorie:** Sport. **Leeftijd:** 4+. Niet de categorie *Kids* kiezen: de app
is voor scholen en ouders, en die categorie heeft eigen, strengere regels.

### Let op: Apple en "een website in een jasje"

Apple weigert apps die alleen een website tonen (richtlijn 4.2). Leg in het
opmerkingenveld uit wat de app doet: trainers vullen langs het veld in
dertig seconden een rapport in, de spelerskaart verandert mee, ouders zien
de groei van hun kind, foto's met de camera, delen van de kaart, de agenda
en afmelden. Wordt hij toch geweigerd, dan zijn de volgende stappen
**pushmeldingen** (nieuw rapport, afgelasting) via Apple en de camera via de
telefoon zelf. Dat is een eigen klus met een serverkant.

---

## Teksten voor de winkelpagina

**Naam (30):** `PlayerPath`

**Ondertitel (30):** `Voor keeper- en voetbalscholen`

**Omschrijving:**

```
PlayerPath is het systeem voor keeper- en voetbalscholen. Trainers, ouders en
spelers gebruiken het samen.

Voor de school en de trainers:
• Rapporten na de training, in een halve minuut per speler.
• Aanwezigheid afvinken, trainingen en groepen plannen.
• Inschrijvingen, aanbod en betalingen op één plek.

Voor ouders en spelers:
• De spelerskaart van je kind, die meegroeit met elke training.
• Zie hoe je kind zich ontwikkelt, met doelen en mijlpalen.
• Trainingen, afmelden en berichten van de school.

De app werkt met het account dat je van je voetbalschool krijgt. Is jouw
school nog geen klant? Kijk op playerpath.nl.
```

**Trefwoorden (100):** `voetbalschool,keeperschool,keeper,voetbal,training,spelerskaart,rapport,trainer,ouders,jeugd`

**Ondersteunings-URL:** `https://playerpath.nl`

---

## Als er iets wijzigt

Aan het platform: niets doen, de app laadt de live site. Een nieuwe
inzending is alleen nodig als het icoon, de naam of de rechten veranderen,
als er een Capacitor-plugin bijkomt, of als Apple een nieuwe SDK eist.

Ander logo? Vervang `public/brand/mark-256.png` (liefst een versie van 1024
pixels, dan is het icoon scherper) en draai `cd mobiel && npm run assets`.

## Later

- **Android / Play Store.** Het project staat klaar in `mobiel/android/`. Een
  nieuw persoonlijk ontwikkelaarsaccount moet de app eerst een paar weken
  door een groep testers laten gebruiken voordat hij openbaar mag; check de
  actuele eis in de Play Console.
- **Pushmeldingen** via Apple en Google, zie hierboven.
- **Betalen met Mollie** opent straks de betaalpagina buiten de app; de
  terugweg na betalen landt dan in Safari. Bekijk dat zodra Mollie aangaat.
