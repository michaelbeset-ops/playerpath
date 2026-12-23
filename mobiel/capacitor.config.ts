import type { CapacitorConfig } from '@capacitor/cli';

/*
 | De app-schil rond PlayerPath.
 |
 | PlayerPath is een Laravel-app die zijn pagina's op de server maakt; die valt
 | niet in een app te bundelen. De schil laadt daarom de echte app, maar dan
 | als app: eigen icoon in de App Store en de Play Store, geen adresbalk, en
 | dezelfde schermen als in de browser. Een wijziging op de server is meteen
 | in de app zichtbaar, zonder nieuwe inzending.
 |
 | `server.url` staat op productie. Voor testen op een toestel kun je hem
 | tijdelijk op je eigen machine zetten (zie APP-STORES.md).
 */
const config: CapacitorConfig = {
    // Ligt vast na de eerste inzending in de stores.
    appId: 'nl.playerpath.app',
    appName: 'PlayerPath',
    webDir: 'www',
    // Zo weet de server én de pagina dat hij in de app draait: dan staat het
    // menu onderin en vraagt hij niet om "zet op je beginscherm" (zie
    // app.blade.php en useAppMode.ts).
    appendUserAgent: 'PlayerPathApp',
    backgroundColor: '#111A2E',
    server: {
        url: 'https://app.playerpath.nl',
        // Kan de app de server niet bereiken (geen bereik, server even weg),
        // dan toont hij dit scherm uit www/ in plaats van een witte pagina.
        // Zonder deze regel wordt www/ nooit gebruikt.
        errorPath: 'index.html',
        // Alleen PlayerPath zelf in de app, ook de subdomeinen van scholen;
        // al het andere (Snapchat, een website van een school, Mollie) opent
        // in de browser van de telefoon.
        allowNavigation: ['app.playerpath.nl', 'playerpath.nl', '*.playerpath.nl'],
        androidScheme: 'https',
        iosScheme: 'https',
    },
    ios: {
        // Net als de app op het beginscherm: de pagina begint onder de
        // statusbalk en eindigt boven de streep onderin, zodat de donkere balk
        // bovenin en de tabbalk onderin niet onder de notch verdwijnen.
        contentInset: 'always',
        limitsNavigationsToAppBoundDomains: false,
    },
    android: {
        allowMixedContent: false,
        captureInput: true,
        // Nooit meekijken met de webview via Chrome op een losse release.
        webContentsDebuggingEnabled: false,
        // Android 15 tekent apps standaard tot onder de statusbalk; dit houdt
        // de balk bovenin en de tabbalk onderin vrij, net als op iOS.
        adjustMarginsForEdgeToEdge: 'auto',
    },
    plugins: {
        SplashScreen: {
            launchShowDuration: 1000,
            backgroundColor: '#111A2E',
            showSpinner: false,
            androidSplashResourceName: 'splash',
            splashFullScreen: false,
            splashImmersive: false,
        },
        StatusBar: {
            // Lichte tekst op de donkere balk bovenin (--topbar).
            style: 'DARK',
            backgroundColor: '#111A2E',
        },
    },
};

export default config;
