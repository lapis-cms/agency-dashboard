<?php

declare(strict_types=1);

namespace Lapis\AgencyDashboard\Tests;

use Lapis\Mcp\McpContext;
use Lapis\Mcp\McpServer;
use Lapis\Testing\LapisTestCase;

use function json_decode;
use function json_encode;

/** Runs the Agency Dashboard test suite against the starter site in tests/site. */
abstract class TestCase extends LapisTestCase
{
    /** The starter site used for plugin tests. */
    protected ?string $siteRoot = __DIR__ . '/site';

    /**
     * Sends a JSON-RPC 2.0 request to the MCP server and returns the decoded response.
     *
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    protected function mcpRpc(array $payload, ?McpContext $context = null): array
    {
        $raw = $this->container->get(McpServer::class)->handleMessage((string) json_encode($payload), $context);

        /** @var array<string, mixed> */
        return (array) json_decode((string) $raw, associative: true);
    }
}
