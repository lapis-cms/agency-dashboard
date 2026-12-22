<?php

declare(strict_types=1);

namespace Lapis\AgencyDashboard;

use Lapis\Plugins\Extend;
use Lapis\Plugins\Plugin;
use Override;

/**
 * Multi-site monitoring dashboard for Lapis CMS agencies: tracks uptime,
 * response times, Lapis/PHP versions, backups and doctor issues across managed
 * client sites via each site's `/up` health endpoint.
 */
final class AgencyDashboardPlugin implements Plugin
{
    /** The plugin's name: the key of `plugins:` in lapis.config.php. */
    #[Override]
    public function name(): string
    {
        return 'agency-dashboard';
    }

    /** Its name in `./lapis plugins`. */
    #[Override]
    public function title(): string
    {
        return 'Agency Dashboard';
    }

    /** Registers the editor panel script; components/ and lang/ are discovered automatically. */
    #[Override]
    public function register(Extend $lapis): void
    {
        $lapis->editorScript(__DIR__ . '/../editor/agency-dashboard.js');
    }
}
