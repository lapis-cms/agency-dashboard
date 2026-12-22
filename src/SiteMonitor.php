<?php

declare(strict_types=1);

namespace Lapis\AgencyDashboard;

use InvalidArgumentException;
use JsonException;
use Lapis\Database\Db;
use SensitiveParameter;
use Tempest\Cryptography\Encryption\Encrypter;

use function array_map;
use function count;
use function gmdate;
use function in_array;
use function json_encode;
use function round;
use function Tempest\Clock\now;
use function Tempest\EventBus\event;
use function Tempest\Intl\translate;
use function trim;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Manages monitored client Lapis sites, runs `/up` health checks, stores check
 * history, computes rolling uptime percentages, prunes old history (> 30 days),
 * and dispatches state-change alerts without flooding while a site stays down.
 *
 * @phpstan-import-type ParsedHealth from HealthParser
 * @phpstan-import-type SiteRecord from SiteRow
 */
// @mago-expect lint:cyclomatic-complexity coordinates site CRUD, encrypted keys, check persistence, pruning and transition alerting.
final readonly class SiteMonitor
{
    /** Number of recent checks included in the uptime percentage calculation. */
    public const int UPTIME_WINDOW = 50;

    /** Days of check history retained before pruning. */
    public const int RETENTION_DAYS = 30;

    /** The database, health probe and Tempest encrypter (for API keys at rest). */
    public function __construct(
        private Db $db,
        private HealthProbe $probe,
        private Encrypter $encrypter,
    ) {}

    /**
     * Registers a new client Lapis site for monitoring.
     *
     * @return SiteRecord
     *
     * @throws InvalidArgumentException when the name, URL or generated slug is invalid or duplicate
     */
    public function addSite(string $name, string $url, #[SensitiveParameter] ?string $apiKey = null): array
    {
        $cleanName = SiteInput::name($name);
        $cleanUrl = SiteInput::url($url);
        $slug = SiteInput::slug($cleanName);

        $exists = null !== $this->db->first('SELECT id FROM agency_sites WHERE slug = ?', [$slug]);

        if ($exists) {
            throw new InvalidArgumentException(translate('agency.error_duplicate_slug', slug: $slug));
        }

        $trimmedKey = null === $apiKey ? '' : trim($apiKey);
        $encryptedKey = '' === $trimmedKey ? null : $this->encrypter->encrypt($trimmedKey)->serialize();
        $createdAt = Db::now();

        $values = [
            'slug' => $slug,
            'name' => $cleanName,
            'url' => $cleanUrl,
            'api_key' => $encryptedKey,
            'last_status' => 'unknown',
            'last_latency_ms' => null,
            'lapis_version' => null,
            'php_version' => null,
            'last_backup_at' => null,
            'doctor_issues' => 0,
            'last_error' => null,
            'last_checked_at' => null,
            'created_at' => $createdAt,
        ];

        $id = $this->db->insert('agency_sites', $values);

        return SiteRow::present(['id' => $id, ...$values], uptime: null, checksCount: 0);
    }

    /**
     * Removes a monitored site and all of its recorded check history.
     */
    public function removeSite(string $slug): bool
    {
        $row = $this->db->first('SELECT id FROM agency_sites WHERE slug = ?', [trim($slug)]);

        if (null === $row) {
            return false;
        }

        $siteId = SiteRow::int($row['id'] ?? 0);

        $this->db->transaction(function () use ($siteId): void {
            $this->db->run('DELETE FROM agency_checks WHERE site_id = ?', [$siteId]);
            $this->db->run('DELETE FROM agency_sites WHERE id = ?', [$siteId]);
        });

        return true;
    }

    /**
     * Lists all monitored sites with their rolling uptime % over the last 50
     * checks. Never returns stored `api_key` values.
     *
     * @return list<SiteRecord>
     */
    public function sites(): array
    {
        return array_map($this->present(...), $this->db->all('SELECT * FROM agency_sites ORDER BY name ASC, id ASC'));
    }

    /**
     * Returns one monitored site by slug (never exposing `api_key`), or null.
     *
     * @return SiteRecord|null
     */
    public function findSite(string $slug): ?array
    {
        $row = $this->db->first('SELECT * FROM agency_sites WHERE slug = ?', [trim($slug)]);

        return null === $row ? null : $this->present($row);
    }

    /**
     * Checks one monitored site immediately, persists history, prunes old
     * checks (> 30 days) and fires state-transition alerts.
     *
     * @return SiteRecord
     *
     * @throws InvalidArgumentException when the site slug does not exist
     */
    public function checkSite(string $slug): array
    {
        $row = $this->db->first('SELECT * FROM agency_sites WHERE slug = ?', [trim($slug)]);

        if (null === $row) {
            throw new InvalidArgumentException(translate('agency.not_found'));
        }

        return $this->checkRow($row);
    }

    /**
     * Checks every registered site in order.
     *
     * @return list<SiteRecord>
     */
    public function checkAll(): array
    {
        return array_map($this->checkRow(...), $this->db->all('SELECT * FROM agency_sites ORDER BY name ASC, id ASC'));
    }

    /**
     * Polls, persists, prunes and alerts for an already-loaded `agency_sites` row.
     *
     * @param array<string, mixed> $row
     *
     * @return SiteRecord
     */
    private function checkRow(array $row): array
    {
        $siteId = SiteRow::int($row['id'] ?? 0);
        $siteUrl = SiteRow::string($row['url'] ?? '');
        $previousStatus = SiteRow::string($row['last_status'] ?? 'unknown');
        $probe = $this->probe->probe($siteUrl, SiteRow::decryptKey($this->encrypter, SiteRow::nullableString($row['api_key'] ?? null)));
        $parsed = HealthParser::parse($probe['http_status'], $probe['body'], $probe['error']);
        $checkedAt = Db::now();

        $this->recordCheck($siteId, $parsed, $probe['latency_ms'], $checkedAt);

        if (SiteStatusChanged::shouldAlert($previousStatus, $parsed['status'])) {
            $change = new SiteStatusChanged(
                slug: SiteRow::string($row['slug'] ?? ''),
                name: SiteRow::string($row['name'] ?? ''),
                url: $siteUrl,
                previousStatus: $previousStatus,
                currentStatus: $parsed['status'],
                error: $parsed['last_error'],
                checkedAt: $checkedAt,
            );
            event($change);
            $this->probe->sendAlert($change);
        }

        $updated = $this->db->first('SELECT * FROM agency_sites WHERE id = ?', [$siteId]);

        return $this->present($updated ?? $row);
    }

    /**
     * Inserts the check row, updates the site summary, and prunes checks older than 30 days.
     *
     * @param ParsedHealth $parsed
     */
    private function recordCheck(int $siteId, array $parsed, int $latencyMs, string $checkedAt): void
    {
        $cutoff = gmdate('Y-m-d H:i:s', now()->getTimestamp()->getSeconds() - (self::RETENTION_DAYS * 86_400));

        try {
            $summaryJson = json_encode($parsed['summary'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $summaryJson = null;
        }

        $this->db->transaction(function () use ($siteId, $parsed, $latencyMs, $summaryJson, $checkedAt, $cutoff): void {
            $this->db->insert('agency_checks', [
                'site_id' => $siteId,
                'status' => $parsed['status'],
                'http_status' => $parsed['http_status'],
                'latency_ms' => $latencyMs,
                'summary' => $summaryJson,
                'checked_at' => $checkedAt,
            ]);

            $this->db->update(
                'agency_sites',
                [
                    'last_status' => $parsed['status'],
                    'last_latency_ms' => $latencyMs,
                    'lapis_version' => $parsed['lapis_version'],
                    'php_version' => $parsed['php_version'],
                    'last_backup_at' => $parsed['last_backup_at'],
                    'doctor_issues' => $parsed['doctor_issues'],
                    'last_error' => $parsed['last_error'],
                    'last_checked_at' => $checkedAt,
                ],
                'id = ?',
                [$siteId],
            );

            $this->db->run('DELETE FROM agency_checks WHERE checked_at < ?', [$cutoff]);
        });
    }

    /**
     * Presents a raw database row together with its rolling uptime statistics.
     *
     * @param array<string, mixed> $row
     *
     * @return SiteRecord
     */
    private function present(array $row): array
    {
        $siteId = SiteRow::int($row['id'] ?? 0);
        $limit = $this->db->limit(self::UPTIME_WINDOW);
        $checks = $this->db->all("SELECT status FROM agency_checks WHERE site_id = ? ORDER BY id DESC{$limit}", [$siteId]);
        $total = count($checks);

        if (0 === $total) {
            return SiteRow::present($row, uptime: null, checksCount: 0);
        }

        $up = 0;

        foreach ($checks as $check) {
            $status = SiteRow::string($check['status'] ?? '');

            if (! in_array($status, ['ok', 'warn'], strict: true)) {
                continue;
            }

            $up++;
        }

        return SiteRow::present($row, uptime: round(($up / $total) * 100, precision: 1), checksCount: $total);
    }
}
