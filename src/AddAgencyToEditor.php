<?php

declare(strict_types=1);

namespace Lapis\AgencyDashboard;

use Lapis\Auth\Auth;
use Lapis\Database\Db;
use Lapis\Events\EditorStateBuilding;
use Tempest\EventBus\EventHandler;

/**
 * Hands the initial agency monitoring list to signed-in admins' editor state
 * (`lapis.plugin('agency-dashboard').sites`). Non-admin editors receive nothing.
 */
final readonly class AddAgencyToEditor
{
    /** Authentication, database and site monitor. */
    public function __construct(
        private Auth $auth,
        private Db $db,
        private SiteMonitor $monitor,
    ) {}

    /** Populates `plugins.agency-dashboard` for admins only. */
    #[EventHandler]
    public function __invoke(EditorStateBuilding $event): void
    {
        $allowed = $this->auth->can('settings');

        if (! $allowed) {
            return;
        }

        $hasTable = $this->db->tableExists('agency_sites');

        if (! $hasTable) {
            return;
        }

        $event->plugin('agency-dashboard', ['sites' => $this->monitor->sites()]);
    }
}
