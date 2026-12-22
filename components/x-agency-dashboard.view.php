<?php
/**
 * Multi-site agency monitoring overview component:
 *
 *   <x-agency-dashboard />
 *
 * Displays all registered client Lapis sites with status, uptime %, latency,
 * Lapis version, backup status and doctor issue count. Never exposes API keys.
 */

$__sites = \Tempest\Container\get(\Lapis\AgencyDashboard\SiteMonitor::class)->sites();
?>
<section class="agency-dashboard" :aria-label="\Tempest\Intl\translate('agency.title')">
    <p :if="[] === $__sites" class="agency-empty">{{ \Tempest\Intl\translate('agency.empty') }}</p>
    <table :if="[] !== $__sites" class="agency-table">
        <thead>
            <tr>
                <th scope="col">{{ \Tempest\Intl\translate('agency.status') }}</th>
                <th scope="col">{{ \Tempest\Intl\translate('agency.site') }}</th>
                <th scope="col">{{ \Tempest\Intl\translate('agency.uptime') }}</th>
                <th scope="col">{{ \Tempest\Intl\translate('agency.latency') }}</th>
                <th scope="col">{{ \Tempest\Intl\translate('agency.version') }}</th>
                <th scope="col">{{ \Tempest\Intl\translate('agency.issues') }}</th>
            </tr>
        </thead>
        <tbody>
            <tr :foreach="$__sites as $__site" :class="'agency-row agency-status-' . $__site['last_status']">
                <td>
                    <span :class="'agency-dot agency-dot-' . $__site['last_status']" aria-hidden="true"></span>
                    <span>{{ \Tempest\Intl\translate('agency.status_' . $__site['last_status']) }}</span>
                </td>
                <td>
                    <strong>{{ $__site['name'] }}</strong>
                    <a :href="$__site['url']" rel="noopener noreferrer" target="_blank">{{ $__site['url'] }}</a>
                </td>
                <td>{{ null === $__site['uptime'] ? '—' : sprintf('%.1f%%', $__site['uptime']) }}</td>
                <td>{{ null === $__site['last_latency_ms'] ? '—' : $__site['last_latency_ms'] . ' ms' }}</td>
                <td>{{ $__site['lapis_version'] ?? '—' }}</td>
                <td>{{ $__site['doctor_issues'] }}</td>
            </tr>
        </tbody>
    </table>
</section>
