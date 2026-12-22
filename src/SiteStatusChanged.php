<?php

declare(strict_types=1);

namespace Lapis\AgencyDashboard;

use function in_array;

/**
 * Dispatched whenever a monitored site transitions into or recovers from a
 * `down` state (`ok`/`warn` → `down`, or `down` → `ok`/`warn`).
 */
final readonly class SiteStatusChanged
{
    /** Builds the state-transition event payload. */
    // @mago-expect lint:excessive-parameter-list event payload carrying site identity, transition states, error and timestamp.
    public function __construct(
        public string $slug,
        public string $name,
        public string $url,
        public string $previousStatus,
        public string $currentStatus,
        public ?string $error,
        public string $checkedAt,
    ) {}

    /**
     * Whether a status transition warrants an outage or recovery alert (no spam while staying down).
     *
     * @pure
     */
    public static function shouldAlert(string $previousStatus, string $currentStatus): bool
    {
        $wentDown = in_array($previousStatus, ['ok', 'warn'], strict: true) && 'down' === $currentStatus;
        $recovered = 'down' === $previousStatus && in_array($currentStatus, ['ok', 'warn'], strict: true);

        return $wentDown || $recovered;
    }
}
