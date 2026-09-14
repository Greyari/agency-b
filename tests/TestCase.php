<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Agency is self-contained: no test should reach the network. Anything
        // that talks to Master Data (the optional sync layer) must fake it.
        Http::preventStrayRequests();
    }
}
