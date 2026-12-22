<?php

declare(strict_types=1);

namespace Lapis\AgencyDashboard;

use function in_array;
use function is_array;
use function json_decode;
use function strtolower;
use function trim;

/**
 * Parses a client Lapis site's `/up` JSON response and HTTP status into a
 * normalized health record for `agency_sites` and `agency_checks`.
 *
 * @phpstan-type ParsedHealth array{
 *     status: 'ok'|'warn'|'down',
 *     http_status: int,
 *     lapis_version: ?string,
 *     php_version: ?string,
 *     last_backup_at: ?string,
 *     doctor_issues: int,
 *     last_error: ?string,
 *     summary: array<string, mixed>,
 * }
 */
// @mago-expect lint:cyclomatic-complexity classifies HTTP status codes, JSON payload states and transport errors into ok/warn/down.
final class HealthParser
{
    /**
     * Parses an HTTP status, response body and optional transport error.
     *
     * @return ParsedHealth
     */
    public static function parse(int $httpStatus, string $body, ?string $transportError = null): array
    {
        $data = self::decode($body);
        $doctor = null === $data ? new DoctorSummary() : DoctorSummary::fromPayload($data);

        if (200 !== $httpStatus) {
            return self::result('down', $httpStatus, $doctor, self::errorForFailure($httpStatus, $data, $transportError));
        }

        if (null === $data) {
            return self::result('down', $httpStatus, $doctor, 'Invalid JSON response from /up');
        }

        $reported = strtolower(DoctorSummary::text($data['status'] ?? null) ?? '');

        if (in_array($reported, ['error', 'down', 'fail', 'maintenance', 'unauthorized'], strict: true)) {
            $error = DoctorSummary::text($data['error'] ?? null) ?? "Site reported status: {$reported}";

            return self::result('down', $httpStatus, $doctor, $error);
        }

        $status = $doctor->doctorIssues > 0 || in_array($reported, ['warn', 'degraded'], strict: true) ? 'warn' : 'ok';

        return self::result($status, $httpStatus, $doctor, null);
    }

    /**
     * Assembles the final ParsedHealth array.
     *
     * @param 'ok'|'warn'|'down' $status
     *
     * @return ParsedHealth
     */
    private static function result(string $status, int $httpStatus, DoctorSummary $doctor, ?string $lastError): array
    {
        return [
            'status' => $status,
            'http_status' => $httpStatus,
            'lapis_version' => $doctor->lapisVersion,
            'php_version' => $doctor->phpVersion,
            'last_backup_at' => $doctor->lastBackupAt,
            'doctor_issues' => $doctor->doctorIssues,
            'last_error' => $lastError,
            'summary' => [
                'status' => $status,
                'http_status' => $httpStatus,
                'lapis_version' => $doctor->lapisVersion,
                'php_version' => $doctor->phpVersion,
                'last_backup_at' => $doctor->lastBackupAt,
                'doctor_issues' => $doctor->doctorIssues,
                'error' => $lastError,
                'checks_count' => $doctor->checksCount,
            ],
        ];
    }

    /**
     * Decodes a JSON object body, or null if not valid JSON.
     *
     * @return array<array-key, mixed>|null
     */
    private static function decode(string $body): ?array
    {
        if ('' === trim($body)) {
            return null;
        }

        /** @var mixed $decoded */
        $decoded = json_decode($body, associative: true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Builds a clear error string for non-200 HTTP or transport failures.
     *
     * @param array<array-key, mixed>|null $data
     */
    private static function errorForFailure(int $httpStatus, ?array $data, ?string $transportError): string
    {
        $error = null === $data ? null : DoctorSummary::text($data['error'] ?? null);

        if (null !== $error) {
            return $httpStatus > 0 ? "HTTP {$httpStatus}: {$error}" : $error;
        }

        $reported = null === $data ? '' : strtolower(DoctorSummary::text($data['status'] ?? null) ?? '');

        if ($httpStatus > 0 && '' !== $reported) {
            return "HTTP {$httpStatus} ({$reported})";
        }

        if (null !== $transportError && '' !== trim($transportError)) {
            return trim($transportError);
        }

        return $httpStatus > 0 ? "HTTP {$httpStatus}" : 'Connection failed';
    }
}
