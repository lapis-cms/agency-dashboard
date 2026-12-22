<?php

declare(strict_types=1);

namespace Lapis\AgencyDashboard;

use InvalidArgumentException;
use SensitiveParameter;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\ExitCode;
use Tempest\Console\Schedule;
use Tempest\Console\Scheduler\Interval;

use function array_key_exists;
use function count;
use function sprintf;
use function strtoupper;
use function trim;

/**
 * Console commands for managing and polling client Lapis sites from the CLI
 * and via Tempest's scheduler (`schedule:run`).
 *
 * @phpstan-import-type SiteRecord from SiteRow
 */
// @mago-expect lint:cyclomatic-complexity four cohesive CLI commands (check, add, status, remove) with table formatting.
final readonly class AgencyCommands
{
    /** The console and the site monitor. */
    public function __construct(
        private Console $console,
        private SiteMonitor $monitor,
    ) {}

    /** Checks one site (by slug) or all sites every 5 minutes and prints a status table. */
    #[Schedule(new Interval(minutes: 5))]
    #[ConsoleCommand(name: 'agency:check', description: 'Checks one or all monitored Lapis sites and prints a status table')]
    public function check(?string $slug = null): ExitCode
    {
        $target = null === $slug ? '' : trim($slug);

        try {
            $sites = '' === $target ? $this->monitor->checkAll() : [$this->monitor->checkSite($target)];
        } catch (InvalidArgumentException $exception) {
            $this->console->error($exception->getMessage());

            return ExitCode::INVALID;
        }

        $this->renderOverview($sites);

        return ExitCode::SUCCESS;
    }

    /** Adds a client site to the agency dashboard (`--key=...` optional). */
    #[ConsoleCommand(name: 'agency:add', description: 'Adds a Lapis site to the agency monitoring dashboard (--key=...)')]
    public function add(string $name, string $url, #[SensitiveParameter] ?string $key = null): ExitCode
    {
        try {
            $site = $this->monitor->addSite($name, $url, $key);
        } catch (InvalidArgumentException $exception) {
            $this->console->error($exception->getMessage());

            return ExitCode::INVALID;
        }

        $keyNote = $site['has_key'] ? ' (API key stored)' : '';
        $this->console->success("Added {$site['name']} [{$site['slug']}] → {$site['url']}{$keyNote}");

        return ExitCode::SUCCESS;
    }

    /** Prints the current monitoring overview across all managed sites. */
    #[ConsoleCommand(name: 'agency:status', description: 'Prints the current agency monitoring overview across all sites')]
    public function status(): ExitCode
    {
        $this->renderOverview($this->monitor->sites());

        return ExitCode::SUCCESS;
    }

    /** Removes a monitored site by slug. */
    #[ConsoleCommand(name: 'agency:remove', description: 'Removes a monitored site from the agency dashboard')]
    public function remove(string $slug): ExitCode
    {
        $removed = $this->monitor->removeSite($slug);

        if (! $removed) {
            $this->console->error("No monitored site found with slug: {$slug}");

            return ExitCode::INVALID;
        }

        $this->console->success("Removed monitored site: {$slug}");

        return ExitCode::SUCCESS;
    }

    /**
     * Prints a formatted status table or an empty-state hint.
     *
     * @param list<SiteRecord> $sites
     */
    private function renderOverview(array $sites): void
    {
        if ([] === $sites) {
            $this->console->writeln('No monitored sites configured. Add one with: ./lapis agency:add <name> <url>');

            return;
        }

        $this->console->writeln(sprintf('%-8s %-20s %-10s %-10s %-10s %-8s %s', 'STATUS', 'SITE', 'LATENCY', 'VERSION', 'UPTIME', 'ISSUES', 'URL'));

        $counts = ['ok' => 0, 'warn' => 0, 'down' => 0];

        foreach ($sites as $site) {
            $this->console->writeln(self::formatRow($site));

            if (null !== $site['last_error'] && '' !== $site['last_error']) {
                $this->console->writeln("         error: {$site['last_error']}");
            }

            if (array_key_exists($site['last_status'], $counts)) {
                $counts[$site['last_status']]++;
            }
        }

        $summary = sprintf('Total: %d (%d ok, %d warn, %d down)', count($sites), $counts['ok'], $counts['warn'], $counts['down']);

        if ($counts['down'] > 0) {
            $this->console->error($summary);

            return;
        }

        if ($counts['warn'] > 0) {
            $this->console->warning($summary);

            return;
        }

        $this->console->success($summary);
    }

    /**
     * Formats one site row for the console status table.
     *
     * @param SiteRecord $site
     */
    private static function formatRow(array $site): string
    {
        return sprintf(
            '%-8s %-20s %-10s %-10s %-10s %-8s %s',
            strtoupper($site['last_status']),
            $site['slug'],
            null === $site['last_latency_ms'] ? '-' : "{$site['last_latency_ms']}ms",
            $site['lapis_version'] ?? '-',
            null === $site['uptime'] ? '-' : sprintf('%.1f%%', $site['uptime']),
            (string) $site['doctor_issues'],
            $site['url'],
        );
    }
}
