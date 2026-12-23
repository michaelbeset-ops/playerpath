<?php

/*
 * Welke routes er in elke pagina meegaan voor route() in de frontend.
 *
 * Standaard zijn dat ze allemaal, ook voor een bezoeker die niet ingelogd is:
 * dan staat de hele beheeromgeving met alle paden in de bron van het
 * inlogscherm. Niets daarvan is zonder rechten te gebruiken, maar een
 * plattegrond geven we niet weg. De frontend gebruikt geen van deze namen;
 * de links naar /beheer staan als gewone paden in de navigatie.
 */
return [
    'except' => [
        'platform.*',
        'impersonate.*',
        'webhooks.*',
        'demo-pay.*',
        'storage.*',
    ],
];
