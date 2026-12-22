<?php

declare(strict_types=1);

namespace Lapis\AgencyDashboard;

use function count;
use function in_array;
use function is_array;
use function is_string;
use function preg_match;
use function strtolower;
use function substr;
use function trim;

/**
 * Extracts Lapis/PHP versions, backup freshness and doctor issue counts from a
 * decoded `/up` JSON payload.
 *
 * @phpstan-type DoctorCheck array{status: string, name: string, message: string}
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect inspects several optional /up payload fields and doctor check formats.
final readonly class DoctorSummary
{
    /** Holds the parsed metadata from `/up`. */
    public function __construct(
        public ?string $lapisVersion = null,
        public ?string $phpVersion = null,
        public ?string $lastBackupAt = null,
        public int $doctorIssues = 0,
        public int $checksCount = 0,
    ) {}

    /**
     * Parses metadata and issue counts from a decoded `/up` JSON array.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromPayload(array $data): self
    {
        $checks = self::extractChecks($data);

        return new self(
            lapisVersion: self::extractVersion($data, $checks),
            phpVersion: self::extractPhpVersion($data, $checks),
            lastBackupAt: self::extractBackupAt($data, $checks),
            doctorIssues: self::countIssues($data, $checks),
            checksCount: count($checks),
        );
    }

    /**
     * Normalizes doctor checks from the `/up` payload.
     *
     * @param array<array-key, mixed> $data
     *
     * @return list<DoctorCheck>
     */
    private static function extractChecks(array $data): array
    {
        /** @var mixed $raw */
        $raw = $data['checks'] ?? null;

        if (! is_array($raw)) {
            return [];
        }

        $checks = [];

        /** @var mixed $entry */
        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $status = strtolower(self::text($entry['status'] ?? null) ?? '');

            if ('' === $status) {
                continue;
            }

            $checks[] = [
                'status' => $status,
                'name' => self::text($entry['name'] ?? null) ?? '',
                'message' => self::text($entry['message'] ?? null) ?? '',
            ];
        }

        return $checks;
    }

    /**
     * Extracts Lapis version from top-level fields or the Updates doctor check.
     *
     * @param array<array-key, mixed> $data
     * @param list<DoctorCheck> $checks
     */
    private static function extractVersion(array $data, array $checks): ?string
    {
        $direct = self::text($data['version'] ?? null) ?? self::text($data['lapis_version'] ?? null);

        if (null !== $direct) {
            return substr($direct, offset: 0, length: 40);
        }

        $message = self::checkMessage($checks, 'updates');

        if (null === $message) {
            return null;
        }

        $matches = [];
        $running = 1 === preg_match('/running\s+v?(\d+\.\d+\.\d+)/i', $message, $matches);

        if ($running) {
            return $matches[1] ?? null;
        }

        $current = 1 === preg_match('/lapis\/cms\s+v?(\d+\.\d+\.\d+)/i', $message, $matches);

        return $current ? $matches[1] ?? null : null;
    }

    /**
     * Extracts PHP version from top-level fields or the PHP doctor check.
     *
     * @param array<array-key, mixed> $data
     * @param list<DoctorCheck> $checks
     */
    private static function extractPhpVersion(array $data, array $checks): ?string
    {
        $direct = self::text($data['php'] ?? null) ?? self::text($data['php_version'] ?? null);

        if (null !== $direct) {
            return substr($direct, offset: 0, length: 40);
        }

        $message = self::checkMessage($checks, 'php');

        if (null === $message) {
            return null;
        }

        $matches = [];
        $matched = 1 === preg_match('/(\d+\.\d+\.\d+(?:-[A-Za-z0-9.]+)?)/', $message, $matches);

        return $matched ? substr($matches[1] ?? '', offset: 0, length: 40) : null;
    }

    /**
     * Extracts the latest backup timestamp from top-level fields or the Backup doctor check.
     *
     * @param array<array-key, mixed> $data
     * @param list<DoctorCheck> $checks
     */
    private static function extractBackupAt(array $data, array $checks): ?string
    {
        $direct = self::text($data['last_backup_at'] ?? null);

        if (null !== $direct) {
            return substr($direct, offset: 0, length: 40);
        }

        /** @var mixed $backup */
        $backup = $data['backup'] ?? null;

        if (is_string($backup) && '' !== trim($backup)) {
            return substr(trim($backup), offset: 0, length: 40);
        }

        if (is_array($backup)) {
            $nested = self::text($backup['last_at'] ?? null) ?? self::text($backup['latest'] ?? null);

            if (null !== $nested) {
                return substr($nested, offset: 0, length: 40);
            }
        }

        $message = self::checkMessage($checks, 'backup');

        if (null === $message) {
            return null;
        }

        $matches = [];
        $matched = 1 === preg_match('/(\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2})?(?:\s*UTC)?)?)/', $message, $matches);

        return $matched ? substr($matches[1] ?? '', offset: 0, length: 40) : null;
    }

    /**
     * Counts warning/failing doctor checks and any top-level security advisories.
     *
     * @param array<array-key, mixed> $data
     * @param list<DoctorCheck> $checks
     */
    private static function countIssues(array $data, array $checks): int
    {
        $issues = 0;

        foreach ($checks as $check) {
            if (! in_array($check['status'], ['warn', 'fail', 'error'], strict: true)) {
                continue;
            }

            $issues++;
        }

        /** @var mixed $advisories */
        $advisories = $data['advisories'] ?? null;

        if (is_array($advisories) && [] !== $advisories) {
            $issues += count($advisories);
        }

        return $issues;
    }

    /**
     * Returns the message of the first check matching `$name` (case-insensitive).
     *
     * @param list<DoctorCheck> $checks
     */
    private static function checkMessage(array $checks, string $name): ?string
    {
        foreach ($checks as $check) {
            if (strtolower($check['name']) !== $name || '' === $check['message']) {
                continue;
            }

            return $check['message'];
        }

        return null;
    }

    /**
     * Returns a trimmed non-empty string, or null.
     *
     * @pure
     */
    public static function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return '' === $trimmed ? null : $trimmed;
    }
}
