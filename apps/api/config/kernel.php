<?php

return [

    /*
    | Where the per-module OpenAPI files live (CLAUDE.md rule 8). They are outside the API folder, so the
    | production image does not carry them; `contracts:check` and the contract assertions run in development and CI.
    */
    'contracts_path' => env('CONTRACTS_PATH', base_path('../../packages/contracts/openapi')),

    /*
    | PDFs (Kernel\Pdf\PdfRenderer) are made by Typst, one program without a server. docker/install-typst.sh puts it in the
    | images; CI and a machine without Docker run the same script.
    */
    'pdf' => [
        'typst' => env('TYPST_BINARY', 'typst'),
        'timeout' => 20,
    ],

];
