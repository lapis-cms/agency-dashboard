<?php

declare(strict_types=1);

namespace Lapis\AgencyDashboard\Tests;

use Lapis\Testing\LapisTestCase;

/** Runs the Agency Dashboard test suite against the starter site in tests/site. */
abstract class TestCase extends LapisTestCase
{
    /** The starter site used for plugin tests. */
    protected ?string $siteRoot = __DIR__ . '/site';
}
