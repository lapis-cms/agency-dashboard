<?php

declare(strict_types=1);

namespace Lapis\AgencyDashboard;

use InvalidArgumentException;
use Lapis\Events\McpRegistering;
use Lapis\Mcp\McpException;
use Lapis\Mcp\McpTool;
use Tempest\EventBus\EventHandler;

use function array_key_exists;
use function count;
use function is_string;
use function trim;

/**
 * Registers admin-only MCP tools for inspecting and checking monitored client
 * sites via Lapis CMS's Model Context Protocol server.
 *
 * @phpstan-import-type SiteRecord from SiteRow
 * @phpstan-type SiteSummary array{total: int, healthy: int, degraded: int, down: int, unknown: int}
 */
final readonly class AddAgencyMcp
{
    /** The site monitor service. */
    public function __construct(
        private SiteMonitor $monitor,
    ) {}

    /** Registers `agency_sites_list` and `agency_site_check` on MCP startup. */
    #[EventHandler]
    public function __invoke(McpRegistering $event): void
    {
        $event->tool(new McpTool(
            name: 'agency_sites_list',
            description: 'Lists all monitored client Lapis sites with status, uptime %, latency, versions, backup freshness, doctor issue counts, and summary totals. Never exposes stored API keys.',
            properties: [],
            required: [],
            handler: $this->listSites(...),
            readOnly: true,
            idempotent: true,
            ability: 'settings',
        ));

        $event->tool(new McpTool(
            name: 'agency_site_check',
            description: 'Runs an immediate /up health check for one monitored client site (by slug) or all monitored sites when slug is omitted.',
            properties: [
                'slug' => [
                    'type' => 'string',
                    'description' => 'Optional monitored site slug to check. Omit to check all sites.',
                ],
            ],
            required: [],
            handler: $this->checkSites(...),
            readOnly: false,
            destructive: false,
            idempotent: true,
            ability: 'settings',
        ));
    }

    /**
     * Lists all monitored sites along with status summary counts.
     *
     * @return array{summary: SiteSummary, sites: list<SiteRecord>}
     */
    private function listSites(): array
    {
        $sites = $this->monitor->sites();

        return [
            'summary' => self::summarize($sites),
            'sites' => $sites,
        ];
    }

    /**
     * Runs a health check for one site (when `slug` is provided) or every site.
     *
     * @param array<string, mixed> $args
     *
     * @return array{site: SiteRecord}|array{summary: SiteSummary, sites: list<SiteRecord>}
     *
     * @throws McpException when `slug` is not a string or does not match a monitored site
     */
    private function checkSites(array $args): array
    {
        $slug = self::extractSlug($args);

        if ('' !== $slug) {
            try {
                return ['site' => $this->monitor->checkSite($slug)];
            } catch (InvalidArgumentException $exception) {
                throw McpException::tool($exception->getMessage());
            }
        }

        $sites = $this->monitor->checkAll();

        return [
            'summary' => self::summarize($sites),
            'sites' => $sites,
        ];
    }

    /**
     * Extracts and trims an optional `slug` string argument.
     *
     * @param array<string, mixed> $args
     *
     * @throws McpException when `slug` is provided but not a string
     */
    private static function extractSlug(array $args): string
    {
        if (! array_key_exists('slug', $args) || null === $args['slug']) {
            return '';
        }

        if (! is_string($args['slug'])) {
            throw McpException::tool("Argument 'slug' must be a string.");
        }

        return trim($args['slug']);
    }

    /**
     * Aggregates status counts across a list of monitored sites.
     *
     * @param list<SiteRecord> $sites
     *
     * @return SiteSummary
     */
    private static function summarize(array $sites): array
    {
        $healthy = 0;
        $degraded = 0;
        $down = 0;
        $unknown = 0;

        foreach ($sites as $site) {
            match ($site['last_status']) {
                'ok' => $healthy++,
                'warn' => $degraded++,
                'down' => $down++,
                default => $unknown++,
            };
        }

        return [
            'total' => count($sites),
            'healthy' => $healthy,
            'degraded' => $degraded,
            'down' => $down,
            'unknown' => $unknown,
        ];
    }
}
