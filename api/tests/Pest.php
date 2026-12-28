<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
| Feature tests here and every module's own tests (app/Modules/<Module>/Tests) boot the application and start
| from a freshly migrated PostgreSQL database. Unit tests in tests/Unit stay plain.
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', '../app/Modules/*/Tests');
