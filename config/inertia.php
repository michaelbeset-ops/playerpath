<?php

/*
 * Alleen wat afwijkt van de standaard van inertia-laravel; de rest vult het
 * pakket zelf aan.
 *
 * De pagina's staan in resources/js/pages, met een kleine p. De standaard is
 * js/Pages: op Windows (Herd) vindt de test die map toch, op Linux (CI,
 * Forge) niet, en dan faalt elke test die op `->component()` controleert met
 * "page component file does not exist".
 */
return [

    'testing' => [

        'ensure_pages_exist' => true,

        'page_paths' => [
            resource_path('js/pages'),
        ],

        'page_extensions' => [
            'js',
            'jsx',
            'svelte',
            'ts',
            'tsx',
            'vue',
        ],

    ],

];
