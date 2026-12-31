<?php

return [

    /*
    | Where the per-module OpenAPI files live (CLAUDE.md rule 8). They are outside the API folder, so the
    | production image does not carry them; `contracts:check` and the contract assertions run in development and CI.
    */
    'contracts_path' => env('CONTRACTS_PATH', base_path('../../packages/contracts/openapi')),

];
