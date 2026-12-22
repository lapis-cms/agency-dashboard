<?php

declare(strict_types=1);

namespace Lapis\AgencyDashboard;

use Tempest\Cryptography\Encryption\Encrypter;
use Throwable;

use function is_int;
use function is_numeric;
use function is_string;

/**
 * Maps raw database rows from `agency_sites` into public `SiteRecord` arrays
 * without ever exposing stored `api_key` values.
 *
 * @phpstan-type SiteRecord array{
 *     id: int,
 *     slug: string,
 *     name: string,
 *     url: string,
 *     has_key: bool,
 *     last_status: string,
 *     last_latency_ms: ?int,
 *     lapis_version: ?string,
 *     php_version: ?string,
 *     last_backup_at: ?string,
 *     doctor_issues: int,
 *     last_error: ?string,
 *     last_checked_at: ?string,
 *     created_at: string,
 *     uptime: ?float,
 *     checks_count: int,
 * }
 */
// @mago-expect lint:cyclomatic-complexity type-safe SQL row mapper across SQLite/MySQL/PostgreSQL scalar representations.
final class SiteRow
{
    /**
     * Builds the public site representation (never including `api_key`).
     *
     * @param array<string, mixed> $row
     *
     * @return SiteRecord
     */
    public static function present(array $row, ?float $uptime, int $checksCount): array
    {
        $rawKey = self::nullableString($row['api_key'] ?? null);

        return [
            'id' => self::int($row['id'] ?? 0),
            'slug' => self::string($row['slug'] ?? ''),
            'name' => self::string($row['name'] ?? ''),
            'url' => self::string($row['url'] ?? ''),
            'has_key' => null !== $rawKey && '' !== $rawKey,
            'last_status' => self::string($row['last_status'] ?? 'unknown'),
            'last_latency_ms' => self::nullableInt($row['last_latency_ms'] ?? null),
            'lapis_version' => self::nullableString($row['lapis_version'] ?? null),
            'php_version' => self::nullableString($row['php_version'] ?? null),
            'last_backup_at' => self::nullableString($row['last_backup_at'] ?? null),
            'doctor_issues' => self::int($row['doctor_issues'] ?? 0),
            'last_error' => self::nullableString($row['last_error'] ?? null),
            'last_checked_at' => self::nullableString($row['last_checked_at'] ?? null),
            'created_at' => self::string($row['created_at'] ?? ''),
            'uptime' => $uptime,
            'checks_count' => $checksCount,
        ];
    }

    /**
     * Coerces a database value to string.
     *
     * @pure
     */
    public static function string(mixed $value): string
    {
        return is_string($value) || is_int($value) ? (string) $value : '';
    }

    /**
     * Coerces a nullable database value to ?string.
     *
     * @pure
     */
    public static function nullableString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * Coerces a database value to int.
     *
     * @pure
     */
    public static function int(mixed $value): int
    {
        return is_int($value) || is_string($value) && is_numeric($value) ? (int) $value : 0;
    }

    /**
     * Coerces a nullable database value to ?int.
     *
     * @pure
     */
    public static function nullableInt(mixed $value): ?int
    {
        if (null === $value) {
            return null;
        }

        return is_int($value) || is_string($value) && is_numeric($value) ? (int) $value : null;
    }

    /** Decrypts a stored API key, returning null if empty or unreadable. */
    public static function decryptKey(Encrypter $encrypter, ?string $ciphertext): ?string
    {
        if (null === $ciphertext || '' === $ciphertext) {
            return null;
        }

        try {
            $plain = $encrypter->decrypt($ciphertext);

            return '' === $plain ? null : $plain;
        } catch (Throwable) {
            return null;
        }
    }
}
