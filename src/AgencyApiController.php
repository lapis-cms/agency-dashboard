<?php

declare(strict_types=1);

namespace Lapis\AgencyDashboard;

use InvalidArgumentException;
use Lapis\Http\EditorApi;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Http\Status;
use Tempest\Router\Get;
use Tempest\Router\Post;

use function Tempest\Intl\translate;

/**
 * Admin-only editor API for the Agency Dashboard (`ability: 'settings'`,
 * `X-Lapis-Token` CSRF header on every write). Stored API keys are never returned.
 */
final readonly class AgencyApiController
{
    /** The editor API guard and the site monitor. */
    public function __construct(
        private EditorApi $api,
        private SiteMonitor $monitor,
    ) {}

    /** Lists all monitored sites with uptime %, latency, versions, backup and doctor issues. */
    #[Get('/_lapis/api/agency/sites')]
    public function list(Request $request): Response
    {
        $denied = $this->api->deny($request, ability: 'settings');

        if (null !== $denied) {
            return $denied;
        }

        return new Json(['ok' => true, 'sites' => $this->monitor->sites()]);
    }

    /** Adds a new site (`{ name, url, api_key? }`). */
    #[Post('/_lapis/api/agency/sites')]
    public function add(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true, ability: 'settings');

        if (null !== $denied) {
            return $denied;
        }

        $name = EditorApi::string($request, 'name');
        $url = EditorApi::string($request, 'url');
        $apiKey = EditorApi::string($request, 'api_key');

        try {
            $site = $this->monitor->addSite($name, $url, '' === $apiKey ? null : $apiKey);
        } catch (InvalidArgumentException $exception) {
            return EditorApi::error($exception->getMessage(), Status::UNPROCESSABLE_CONTENT);
        }

        return new Json(['ok' => true, 'site' => $site], Status::CREATED);
    }

    /** Triggers an immediate health check for a single site. */
    #[Post('/_lapis/api/agency/sites/{slug}/check')]
    public function check(Request $request, string $slug): Response
    {
        $denied = $this->api->deny($request, write: true, ability: 'settings');

        if (null !== $denied) {
            return $denied;
        }

        try {
            $site = $this->monitor->checkSite($slug);
        } catch (InvalidArgumentException $exception) {
            return EditorApi::error($exception->getMessage(), Status::NOT_FOUND);
        }

        return new Json(['ok' => true, 'site' => $site]);
    }

    /** Triggers an immediate health check for every monitored site. */
    #[Post('/_lapis/api/agency/check-all')]
    public function checkAll(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true, ability: 'settings');

        if (null !== $denied) {
            return $denied;
        }

        return new Json(['ok' => true, 'sites' => $this->monitor->checkAll()]);
    }

    /** Removes a monitored site and its check history. */
    #[Post('/_lapis/api/agency/sites/{slug}/delete')]
    public function delete(Request $request, string $slug): Response
    {
        $denied = $this->api->deny($request, write: true, ability: 'settings');

        if (null !== $denied) {
            return $denied;
        }

        $removed = $this->monitor->removeSite($slug);

        if (! $removed) {
            return EditorApi::error(translate('agency.not_found'), Status::NOT_FOUND);
        }

        return new Json(['ok' => true]);
    }
}
