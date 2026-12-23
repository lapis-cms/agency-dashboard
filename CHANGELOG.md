# Changelog

## 1.1.1 – 2026-12-23

- Remove the Composer advisory exception and test with the patched Tempest 3.x branch.
- Audit dependencies weekly, pin GitHub Actions and verify Packagist updates after each release.

## 1.1.0 – 2026-12-22

- Added MCP (Model Context Protocol) tool support for Lapis CMS 1.3+: `agency_sites_list` (read-only, admin-only) and `agency_site_check` (admin-only, single site or all sites).
- Bumped `lapis/cms` requirement to `^1.3`.

## 1.0.0 – 2026-12-22

Initial release: Multi-site monitoring dashboard polling `/up` health endpoints every 5 minutes, encrypted API keys, rolling 50-check uptime tracking, status-transition alerts and webhook notifications, `./lapis agency:*` CLI commands, More → Agency Dashboard panel, and `<x-agency-dashboard />` component. English and Hungarian texts.
