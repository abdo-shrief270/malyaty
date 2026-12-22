<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Tests wipe their database (RefreshDatabase runs from here). Without api/.env.testing Laravel would fall back
     * to the database in .env, so stop before anything is touched unless the name says it is a test database.
     *
     * @return array<class-string, class-string>
     */
    protected function setUpTraits()
    {
        $connection = config('database.default');
        $database = (string) config("database.connections.{$connection}.database");

        if (! str_contains($database, 'test')) {
            throw new RuntimeException(
                "Refusing to run tests on the database [{$database}]. Copy .env.testing.example to .env.testing and point DB_DATABASE at a test database."
            );
        }

        return parent::setUpTraits();
    }
}
