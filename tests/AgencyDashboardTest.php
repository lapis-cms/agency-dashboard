<?php

declare(strict_types=1);

use Lapis\AgencyDashboard\HealthParser;
use Lapis\AgencyDashboard\HealthProbe;
use Lapis\AgencyDashboard\SiteMonitor;
use Lapis\AgencyDashboard\SiteStatusChanged;
use Lapis\Auth\Role;
use Lapis\Database\Db;
use Symfony\Component\Yaml\Yaml;
use Tempest\Http\Status;

use function Tempest\Container\get;

it('is discovered by Lapis', function () {
    $this->assertPluginLoaded('agency-dashboard');
});

it('adds, lists, and removes sites without ever exposing api_key', function () {
    $monitor = get(SiteMonitor::class);
    $clientToken = 'token-' . bin2hex(random_bytes(8));

    $added = $monitor->addSite('Acme Corp', 'https://acme.example/', apiKey: $clientToken);

    expect($added)
        ->toMatchArray([
            'slug' => 'acme-corp',
            'name' => 'Acme Corp',
            'url' => 'https://acme.example',
            'has_key' => true,
            'last_status' => 'unknown',
            'doctor_issues' => 0,
            'uptime' => null,
        ])
        ->and(array_key_exists('api_key', $added))
        ->toBeFalse();

    $storedKey = get(Db::class)->value('SELECT api_key FROM agency_sites WHERE slug = ?', ['acme-corp']);
    expect($storedKey)->toBeString()->not->toContain($clientToken);

    $sites = $monitor->sites();
    expect($sites)
        ->toHaveCount(1)
        ->and(array_key_exists('api_key', $sites[0]))
        ->toBeFalse()
        ->and($sites[0]['has_key'])
        ->toBeTrue();

    expect(HealthProbe::headers($clientToken))->toMatchArray([
        'Authorization' => "Bearer {$clientToken}",
    ]);

    expect($monitor->removeSite('acme-corp'))
        ->toBeTrue()
        ->and($monitor->removeSite('acme-corp'))
        ->toBeFalse()
        ->and($monitor->sites())
        ->toBeEmpty();
});

it('checks healthy, degraded (warn), and down sites via FakeHttpFetcher', function () {
    $monitor = get(SiteMonitor::class);
    $clientToken = 'token-' . bin2hex(random_bytes(8));

    $monitor->addSite('Healthy Site', 'https://healthy.example');
    $monitor->addSite('Degraded Site', 'https://degraded.example', apiKey: $clientToken);
    $monitor->addSite('Outage Site', 'https://outage.example');
    $monitor->addSite('Unreachable Site', 'https://offline.example');

    $http = $this->fakeHttp([
        'healthy.example/up' => json_encode(
            [
                'status' => 'ok',
                'version' => '1.4.2',
                'php' => '8.5.1',
                'last_backup_at' => '2026-12-22 03:00 UTC',
                'checks' => [
                    ['status' => 'ok', 'name' => 'PHP', 'message' => '8.5.1'],
                    ['status' => 'ok', 'name' => 'Backup', 'message' => 'the latest: 2026-12-22 03:00 UTC'],
                ],
            ],
            JSON_THROW_ON_ERROR,
        ),
        'degraded.example/up' => json_encode(
            [
                'status' => 'ok',
                'checks' => [
                    ['status' => 'ok', 'name' => 'PHP', 'message' => '8.5.0'],
                    ['status' => 'warn', 'name' => 'Updates', 'message' => 'lapis/cms 1.5.0 is available (running 1.4.0) – run composer update lapis/cms'],
                    ['status' => 'warn', 'name' => 'Backup', 'message' => 'the latest is from 2026-12-10 – is cron running (schedule:run)?'],
                ],
            ],
            JSON_THROW_ON_ERROR,
        ),
        'outage.example/up' => json_encode(
            [
                'status' => 'error',
                'checks' => [
                    ['status' => 'fail', 'name' => 'storage/cache', 'message' => 'not writable by the web server'],
                ],
            ],
            JSON_THROW_ON_ERROR,
        ),
    ]);

    $results = $monitor->checkAll();
    $bySlug = array_column($results, null, 'slug');

    expect($http->requested)->toEqualCanonicalizing([
        'https://healthy.example/up',
        'https://degraded.example/up',
        'https://outage.example/up',
        'https://offline.example/up',
    ]);

    expect($bySlug['healthy-site'])->toMatchArray([
        'last_status' => 'ok',
        'lapis_version' => '1.4.2',
        'php_version' => '8.5.1',
        'last_backup_at' => '2026-12-22 03:00 UTC',
        'doctor_issues' => 0,
        'last_error' => null,
        'uptime' => 100.0,
    ]);

    expect($bySlug['degraded-site'])->toMatchArray([
        'last_status' => 'warn',
        'lapis_version' => '1.4.0',
        'php_version' => '8.5.0',
        'last_backup_at' => '2026-12-10',
        'doctor_issues' => 2,
        'last_error' => null,
        'uptime' => 100.0,
    ]);

    expect($bySlug['outage-site'])
        ->toMatchArray([
            'last_status' => 'down',
            'doctor_issues' => 1,
            'uptime' => 0.0,
        ])
        ->and($bySlug['outage-site']['last_error'])
        ->not->toBeNull();

    expect($bySlug['unreachable-site'])
        ->toMatchArray([
            'last_status' => 'down',
            'uptime' => 0.0,
        ])
        ->and($bySlug['unreachable-site']['last_error'])
        ->toContain('404');
});

it('calculates rolling uptime percentage, prunes old checks, and fires alerts only on state transitions', function () {
    $monitor = get(SiteMonitor::class);
    $site = $monitor->addSite('Alert Site', 'https://alert.example');

    // Seed an old check (> 30 days) to verify pruning.
    get(Db::class)->insert('agency_checks', [
        'site_id' => $site['id'],
        'status' => 'down',
        'http_status' => 503,
        'latency_ms' => 120,
        'summary' => null,
        'checked_at' => '2020-01-01 00:00:00',
    ]);

    $this->eventBus->recordEventDispatches();

    putenv('AGENCY_ALERT_WEBHOOK=https://hooks.example/agency');

    try {
        // 1) unknown -> ok: no alert
        $http = $this->fakeHttp([
            'alert.example/up' => '{"status":"ok"}',
            'hooks.example/agency' => '{"ok":true}',
        ]);
        $r1 = $monitor->checkSite('alert-site');
        expect($r1['last_status'])
            ->toBe('ok')
            ->and($r1['uptime'])
            ->toBe(100.0)
            ->and($http->posted)
            ->toHaveCount(0);
        $this->eventBus->assertNotDispatched(SiteStatusChanged::class);

        // Old 2020 check must have been pruned.
        $remaining = (int) get(Db::class)->value('SELECT COUNT(*) FROM agency_checks WHERE site_id = ?', [$site['id']]);
        expect($remaining)->toBe(1);

        // 2) ok -> down: fires 1 event + 1 webhook
        $http = $this->fakeHttp([
            'hooks.example/agency' => '{"ok":true}',
        ]);
        $r2 = $monitor->checkSite('alert-site');
        expect($r2['last_status'])
            ->toBe('down')
            ->and($r2['uptime'])
            ->toBe(50.0)
            ->and($http->posted)
            ->toHaveCount(1)
            ->and($http->posted[0]['url'])
            ->toBe('https://hooks.example/agency')
            ->and($http->posted[0]['body']['status'])
            ->toBe('down');
        $this->eventBus->assertDispatched(
            SiteStatusChanged::class,
            static fn (SiteStatusChanged $event): bool => 'ok' === $event->previousStatus && 'down' === $event->currentStatus,
            count: 1,
        );

        // 3) down -> down: NO spam (still 1 event, 0 new webhooks)
        $r3 = $monitor->checkSite('alert-site');
        expect($r3['last_status'])
            ->toBe('down')
            ->and($r3['uptime'])
            ->toBe(33.3)
            ->and($http->posted)
            ->toHaveCount(1);
        $this->eventBus->assertDispatched(SiteStatusChanged::class, count: 1);

        // 4) down -> ok: recovery fires 2nd event + 2nd webhook
        $http->respond('alert.example/up', '{"status":"ok"}');
        $r4 = $monitor->checkSite('alert-site');
        expect($r4['last_status'])
            ->toBe('ok')
            ->and($r4['uptime'])
            ->toBe(50.0)
            ->and($http->posted)
            ->toHaveCount(2)
            ->and($http->posted[1]['body']['previous_status'])
            ->toBe('down')
            ->and($http->posted[1]['body']['status'])
            ->toBe('ok');
        $this->eventBus->assertDispatched(SiteStatusChanged::class, count: 2);
    } finally {
        putenv('AGENCY_ALERT_WEBHOOK');
    }
});

it('enforces admin-only auth and CSRF on agency API endpoints and never leaks api_key', function () {
    // Guest gets 401
    $this->http->get('/_lapis/api/agency/sites')->assertStatus(Status::UNAUTHORIZED);
    $this->api()->post('agency/sites', ['name' => 'Guest Site', 'url' => 'https://guest.example'])->assertStatus(Status::UNAUTHORIZED);

    // Editor (non-admin) gets 403
    $this->actingAsEditor('writer@example.com', role: Role::Editor);
    $this->http->get('/_lapis/api/agency/sites')->assertStatus(Status::FORBIDDEN);
    $this->api()->post('agency/sites', ['name' => 'Editor Site', 'url' => 'https://editor.example'])->assertStatus(Status::FORBIDDEN);
    expect(array_key_exists('sites', $this->editorState('/')['plugins']['agency-dashboard'] ?? []))->toBeFalse();

    // Admin without CSRF token gets 403 on writes
    $this->actingAsEditor('admin@example.com', role: Role::Admin);
    $this->api()->post('agency/sites', ['name' => 'No Token', 'url' => 'https://notoken.example'], withToken: false)->assertStatus(Status::FORBIDDEN);

    // Admin with CSRF token can add, list, check, check-all, and delete
    $this->fakeHttp([
        'client.example/up' => '{"status":"ok","version":"1.5.0","php":"8.5.0"}',
    ]);

    $clientToken = 'token-' . bin2hex(random_bytes(8));
    $created = $this
        ->api()
        ->post('agency/sites', [
            'name' => 'Client One',
            'url' => 'https://client.example',
            'api_key' => $clientToken,
        ])
        ->assertStatus(Status::CREATED);

    expect($created->body)
        ->toBeArray()
        ->and($created->body['site']['slug'])
        ->toBe('client-one')
        ->and($created->body['site']['has_key'])
        ->toBeTrue()
        ->and(array_key_exists('api_key', $created->body['site']))
        ->toBeFalse();

    $listed = $this->http->get('/_lapis/api/agency/sites')->assertOk();
    expect($listed->body['sites'])
        ->toHaveCount(1)
        ->and(array_key_exists('api_key', $listed->body['sites'][0]))
        ->toBeFalse()
        ->and(json_encode($listed->body))
        ->not->toContain($clientToken);

    $checked = $this->api()->post('agency/sites/client-one/check')->assertOk();
    expect($checked->body['site']['last_status'])
        ->toBe('ok')
        ->and($checked->body['site']['lapis_version'])
        ->toBe('1.5.0');

    $checkedAll = $this->api()->post('agency/check-all')->assertOk();
    expect($checkedAll->body['sites'])
        ->toHaveCount(1)
        ->and($checkedAll->body['sites'][0]['last_status'])
        ->toBe('ok');

    // Admin editor state includes agency sites without api_key
    $editorSites = $this->editorState('/')['plugins']['agency-dashboard']['sites'];
    expect($editorSites)
        ->toHaveCount(1)
        ->and(array_key_exists('api_key', $editorSites[0]))
        ->toBeFalse();

    $this->api()->post('agency/sites/client-one/delete')->assertOk();
    expect($this->http->get('/_lapis/api/agency/sites')->assertOk()->body['sites'])->toBeEmpty();
});

it('supports CLI commands agency:add, agency:check, agency:status, and agency:remove', function () {
    $this->fakeHttp([
        'cli-site.example/up' => '{"status":"ok","version":"1.6.0","php":"8.5.0"}',
    ]);

    $clientToken = 'cli-' . bin2hex(random_bytes(8));

    $this->console
        ->call('agency:add', ['CLI Site', 'https://cli-site.example', "--key={$clientToken}"])
        ->assertSuccess()
        ->assertContains('cli-site')
        ->assertContains('API key stored');

    $this->console
        ->call('agency:check cli-site')
        ->assertSuccess()
        ->assertContains('OK')
        ->assertContains('cli-site')
        ->assertContains('1.6.0');

    $this->console
        ->call('agency:status')
        ->assertSuccess()
        ->assertContains('OK')
        ->assertContains('100.0%')
        ->assertContains('https://cli-site.example');

    $this->console
        ->call('agency:remove cli-site')
        ->assertSuccess()
        ->assertContains('Removed monitored site: cli-site');

    $this->console
        ->call('agency:remove cli-site')
        ->assertExitCode(Tempest\Console\ExitCode::INVALID);
});

it('renders the <x-agency-dashboard /> component without leaking keys', function () {
    $monitor = get(SiteMonitor::class);
    $clientToken = 'hidden-' . bin2hex(random_bytes(8));
    $monitor->addSite('Public Status Site', 'https://status.example', apiKey: $clientToken);
    $this->fakeHttp([
        'status.example/up' => '{"status":"ok","version":"1.7.0"}',
    ]);
    $monitor->checkSite('public-status-site');

    $html = get(Tempest\View\ViewRenderer::class)->render('<x-agency-dashboard />');

    expect($html)
        ->toContain('Public Status Site')
        ->toContain('https://status.example')
        ->toContain('1.7.0')
        ->toContain('100.0%')
        ->not->toContain($clientToken);
});

it('parses HTTP 503 responses and maintains EN/HU translation parity', function () {
    $maintenance = HealthParser::parse(503, '{"status":"maintenance"}');
    expect($maintenance)
        ->toMatchArray([
            'status' => 'down',
            'http_status' => 503,
            'last_error' => 'HTTP 503 (maintenance)',
        ]);

    $timeout = HealthParser::parse(0, '', 'Connection timed out');
    expect($timeout)
        ->toMatchArray([
            'status' => 'down',
            'http_status' => 0,
            'last_error' => 'Connection timed out',
        ]);

    $en = Yaml::parseFile(__DIR__ . '/../lang/messages.en.yml');
    $hu = Yaml::parseFile(__DIR__ . '/../lang/messages.hu.yml');
    expect(array_keys($en['agency']))->toBe(array_keys($hu['agency']));
});
