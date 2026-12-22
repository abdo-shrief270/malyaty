<?php

use Illuminate\Support\Facades\Auth;
use Pest\TestSuite;
use Tests\TestCase;

/** The running test, for helpers that make requests. */
function testCase(): TestCase
{
    $test = TestSuite::getInstance()->test;
    assert($test instanceof TestCase);

    return $test;
}

/** The test client with nobody signed in, for the routes a guest may call. */
function asGuest(): TestCase
{
    Auth::forgetGuards();

    return testCase()->flushHeaders();
}
