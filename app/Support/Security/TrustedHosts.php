<?php

namespace App\Support\Security;

/**
 * Op welke adressen de app antwoordt.
 *
 * Het adres uit APP_URL, het basisdomein met de subdomeinen van de scholen als
 * APP_DOMAIN gezet is, en wat er los in APP_TRUSTED_HOSTS staat. Een verzoek
 * met een ander adres krijgt een 400.
 */
class TrustedHosts
{
    /** @return list<string> reguliere expressies, van begin tot eind verankerd */
    public static function patterns(): array
    {
        $hosts = array_filter([
            parse_url((string) config('app.url'), PHP_URL_HOST) ?: null,
            ...config('app.trusted_hosts', []),
        ]);

        $patronen = array_map(fn (string $host) => '^'.preg_quote($host).'$', $hosts);

        if (filled(config('app.domain'))) {
            $patronen[] = '^([a-z0-9-]+\.)?'.preg_quote((string) config('app.domain')).'$';
        }

        return array_values(array_unique($patronen));
    }
}
