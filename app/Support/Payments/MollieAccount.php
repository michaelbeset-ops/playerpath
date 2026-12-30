<?php

namespace App\Support\Payments;

use Mollie\Api\Exceptions\UnauthorizedException;
use Mollie\Api\MollieApiClient;

/** Praten met één Mollie-rekening: de verbinding, en van wie hij is. */
class MollieAccount
{
    /** Zoals Mollie ze uitgeeft: test_ of live_ en dan minstens dertig tekens. */
    public const VORM = '/^(live|test)_[A-Za-z0-9]{30,100}$/';

    public function client(string $key): MollieApiClient
    {
        $client = new MollieApiClient;
        $client->setApiKey($key);

        return $client;
    }

    /**
     * Klopt deze sleutel, en van welke rekening is hij?
     *
     * @return array{profile_id: string, name: string, live: bool, methods: list<string>}|null null als Mollie hem niet kent
     */
    public function describe(string $key): ?array
    {
        $client = $this->client($key);

        try {
            $profiel = $client->profiles->getCurrent();
            $methodes = $client->methods->allEnabled();
        } catch (UnauthorizedException) {
            return null;
        }

        $lijst = [];

        foreach ($methodes as $methode) {
            $lijst[] = (string) $methode->id;
        }

        return [
            'profile_id' => (string) $profiel->id,
            'name' => (string) $profiel->name,
            'live' => str_starts_with($key, 'live_'),
            'methods' => $lijst,
        ];
    }
}
