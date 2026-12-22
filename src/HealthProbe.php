<?php

declare(strict_types=1);

namespace Lapis\AgencyDashboard;

use GuzzleHttp\Client;
use Lapis\Assets\HttpFetcher;
use Lapis\Assets\TempestHttpFetcher;
use RuntimeException;
use SensitiveParameter;
use Tempest\Container\Container;
use Throwable;

use function hrtime;
use function in_array;
use function max;
use function parse_url;
use function preg_match;
use function round;
use function rtrim;
use function strtolower;
use function Tempest\env;
use function trim;

use const PHP_URL_SCHEME;

/**
 * Performs `/up` health probes and delivers optional state-change alert
 * webhooks through Lapis's `HttpFetcher` (so tests using `FakeHttpFetcher`
 * never touch the network).
 *
 * @phpstan-type ProbeResult array{http_status: int, body: string, latency_ms: int, error: ?string}
 */
final readonly class HealthProbe
{
    /** Timeout in seconds for authenticated `/up` probes. */
    private const int TIMEOUT = 10;

    /** Resolves `HttpFetcher` lazily so tests replacing it with `fakeHttp()` take effect immediately. */
    public function __construct(
        private Container $container,
    ) {}

    /**
     * Builds HTTP request headers for a site's `/up` check.
     *
     * @return array<string, string>
     */
    public static function headers(#[SensitiveParameter] ?string $apiKey = null): array
    {
        $headers = [
            'User-Agent' => 'lapis-agency-dashboard',
            'Accept' => 'application/json',
        ];

        $trimmed = null === $apiKey ? '' : trim($apiKey);

        if ('' !== $trimmed) {
            $headers['Authorization'] = "Bearer {$trimmed}";
        }

        return $headers;
    }

    /**
     * Calls `GET <url>/up` and measures latency in milliseconds.
     *
     * @return ProbeResult
     */
    public function probe(string $baseUrl, #[SensitiveParameter] ?string $apiKey = null): array
    {
        $endpoint = rtrim($baseUrl, characters: '/') . '/up';
        $started = hrtime(as_number: true);
        $trimmedKey = null === $apiKey ? '' : trim($apiKey);
        $http = $this->container->get(HttpFetcher::class);
        [$status, $body, $error] =
            $http instanceof TempestHttpFetcher && '' !== $trimmedKey
                ? $this->authenticatedGet($endpoint, $trimmedKey)
                : $this->fetcherGet($http, $endpoint);

        $elapsedNs = hrtime(as_number: true) - $started;
        $latencyMs = max(0, (int) round($elapsedNs / 1_000_000));

        return [
            'http_status' => $status,
            'body' => $body,
            'latency_ms' => $latencyMs,
            'error' => $error,
        ];
    }

    /**
     * Posts a state-change alert to `AGENCY_ALERT_WEBHOOK` when configured in `.env`.
     */
    public function sendAlert(SiteStatusChanged $change): void
    {
        $url = trim((string) env('AGENCY_ALERT_WEBHOOK', default: ''));

        if ('' === $url) {
            return;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if (! in_array($scheme, ['http', 'https'], strict: true)) {
            return;
        }

        $this->container->get(HttpFetcher::class)->postJson($url, [
            'event' => 'agency.site_status_changed',
            'slug' => $change->slug,
            'name' => $change->name,
            'url' => $change->url,
            'previous_status' => $change->previousStatus,
            'status' => $change->currentStatus,
            'error' => $change->error,
            'checked_at' => $change->checkedAt,
        ]);
    }

    /**
     * Executes a GET through `HttpFetcher::get()` (used for unauthenticated probes and all test doubles).
     *
     * @return array{0: int, 1: string, 2: ?string}
     */
    private function fetcherGet(HttpFetcher $http, string $endpoint): array
    {
        try {
            $body = $http->get($endpoint);

            return [200, $body, null];
        } catch (RuntimeException $exception) {
            $matches = [];
            $matched = 1 === preg_match('/\((\d+)\)/', $exception->getMessage(), $matches);
            $status = $matched ? (int) ($matches[1] ?? 0) : 0;

            return [$status, '', $exception->getMessage()];
        }
    }

    /**
     * Executes an authenticated GET with `Authorization: Bearer <api_key>` in production.
     *
     * @return array{0: int, 1: string, 2: ?string}
     */
    private function authenticatedGet(string $endpoint, #[SensitiveParameter] string $apiKey): array
    {
        $client = new Client([
            'timeout' => self::TIMEOUT,
            'connect_timeout' => 5,
            'http_errors' => false,
        ]);

        try {
            $response = $client->request('GET', $endpoint, [
                'headers' => self::headers($apiKey),
            ]);

            return [$response->getStatusCode(), (string) $response->getBody(), null];
        } catch (Throwable $exception) {
            return [0, '', $exception->getMessage()];
        }
    }
}
