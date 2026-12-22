<?php

declare(strict_types=1);

use Lapis\AgencyDashboard\SiteMonitor;
use Lapis\Mcp\McpContext;

use function Tempest\Container\get;

it('exposes agency MCP tools only to admins and hides write tools in read-only mode', function () {
    $adminCtx = new McpContext(transport: 'http', readOnly: false, role: 'admin');
    $adminRoCtx = new McpContext(transport: 'http', readOnly: true, role: 'admin');
    $editorCtx = new McpContext(transport: 'http', readOnly: false, role: 'editor');

    $adminTools = array_column($this->mcpRpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $adminCtx)['result']['tools'], 'name');
    $adminRoTools = array_column($this->mcpRpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $adminRoCtx)['result']['tools'], 'name');
    $editorTools = array_column($this->mcpRpc(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list'], $editorCtx)['result']['tools'], 'name');

    expect($adminTools)
        ->toContain('agency_sites_list', 'agency_site_check')
        ->and($adminRoTools)
        ->toContain('agency_sites_list')
        ->not->toContain('agency_site_check')->and($editorTools)
        ->not->toContain('agency_sites_list', 'agency_site_check');

    // Agency sites are admin-only and must not be exposed via an ungated MCP resource.
    $resources = array_column($this->mcpRpc(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'resources/list'], $editorCtx)['result']['resources'], 'uri');
    expect($resources)->not->toContain('lapis://agency/sites');

    // Direct tools/call by an Editor is denied for both tools.
    $editorList = $this->mcpRpc([
        'jsonrpc' => '2.0',
        'id' => 5,
        'method' => 'tools/call',
        'params' => ['name' => 'agency_sites_list', 'arguments' => []],
    ], $editorCtx);

    $editorCheck = $this->mcpRpc([
        'jsonrpc' => '2.0',
        'id' => 6,
        'method' => 'tools/call',
        'params' => ['name' => 'agency_site_check', 'arguments' => []],
    ], $editorCtx);

    expect($editorList['result']['isError'])
        ->toBeTrue()
        ->and($editorList['result']['content'][0]['text'])
        ->toContain('administrator')
        ->and($editorCheck['result']['isError'])
        ->toBeTrue()
        ->and($editorCheck['result']['content'][0]['text'])
        ->toContain('administrator');
});

it('lists monitored sites with summary counts without ever leaking api_key', function () {
    $monitor = get(SiteMonitor::class);
    $secretToken = 'secret-' . bin2hex(random_bytes(8));

    $monitor->addSite('Alpha', 'https://alpha.example', apiKey: $secretToken);
    $monitor->addSite('Beta', 'https://beta.example');
    $monitor->addSite('Gamma', 'https://gamma.example');
    $monitor->addSite('Delta', 'https://delta.example');

    $this->fakeHttp([
        'alpha.example/up' => '{"status":"ok","version":"1.3.0","php":"8.5.0"}',
        'beta.example/up' => '{"status":"warn","checks":[{"status":"warn","name":"Backup","message":"stale"}]}',
        'gamma.example/up' => '{"status":"error"}',
    ]);

    $monitor->checkSite('alpha');
    $monitor->checkSite('beta');
    $monitor->checkSite('gamma');

    $roAdmin = new McpContext(transport: 'http', readOnly: true, role: 'admin');
    $response = $this->mcpRpc([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'agency_sites_list', 'arguments' => []],
    ], $roAdmin);

    $result = $response['result'];
    $structured = $result['structuredContent'];

    expect($result['isError'])
        ->toBeFalse()
        ->and($structured['summary'])
        ->toBe([
            'total' => 4,
            'healthy' => 1,
            'degraded' => 1,
            'down' => 1,
            'unknown' => 1,
        ])
        ->and($structured['sites'])
        ->toHaveCount(4)
        ->and($result['content'][0]['text'])
        ->not->toContain($secretToken);

    foreach ($structured['sites'] as $site) {
        expect(array_key_exists('api_key', $site))->toBeFalse();
    }

    $bySlug = array_column($structured['sites'], null, 'slug');
    expect($bySlug['alpha']['has_key'])->toBeTrue();
});

it('checks one site or all sites via agency_site_check and enforces read-only and valid slugs', function () {
    $monitor = get(SiteMonitor::class);

    $monitor->addSite('One', 'https://one.example');
    $monitor->addSite('Two', 'https://two.example');

    $http = $this->fakeHttp([
        'one.example/up' => '{"status":"ok","version":"1.3.0","php":"8.5.0"}',
        'two.example/up' => '{"status":"warn","checks":[{"status":"warn","name":"Updates","message":"update"}]}',
    ]);

    $adminCtx = new McpContext(transport: 'http', readOnly: false, role: 'admin');
    $roAdminCtx = new McpContext(transport: 'http', readOnly: true, role: 'admin');

    // Read-only mode blocks agency_site_check.
    $blocked = $this->mcpRpc([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'agency_site_check', 'arguments' => ['slug' => 'one']],
    ], $roAdminCtx);

    expect($blocked['result']['isError'])
        ->toBeTrue()
        ->and($blocked['result']['content'][0]['text'])
        ->toContain('read-only')
        ->and($http->requested)
        ->toBeEmpty();

    // Unknown slug returns a tool error.
    $unknown = $this->mcpRpc([
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/call',
        'params' => ['name' => 'agency_site_check', 'arguments' => ['slug' => 'does-not-exist']],
    ], $adminCtx);

    expect($unknown['result']['isError'])->toBeTrue();

    // Non-string slug returns a tool error.
    $invalidType = $this->mcpRpc([
        'jsonrpc' => '2.0',
        'id' => 3,
        'method' => 'tools/call',
        'params' => ['name' => 'agency_site_check', 'arguments' => ['slug' => 123]],
    ], $adminCtx);

    expect($invalidType['result']['isError'])
        ->toBeTrue()
        ->and($invalidType['result']['content'][0]['text'])
        ->toContain('string');

    // Single-site check via slug.
    $single = $this->mcpRpc([
        'jsonrpc' => '2.0',
        'id' => 4,
        'method' => 'tools/call',
        'params' => ['name' => 'agency_site_check', 'arguments' => ['slug' => 'one']],
    ], $adminCtx);

    expect($single['result']['isError'])
        ->toBeFalse()
        ->and($single['result']['structuredContent']['site'])
        ->toMatchArray([
            'slug' => 'one',
            'last_status' => 'ok',
            'lapis_version' => '1.3.0',
        ])
        ->and($http->requested)
        ->toBe(['https://one.example/up']);

    // Check all sites when slug is omitted.
    $all = $this->mcpRpc([
        'jsonrpc' => '2.0',
        'id' => 5,
        'method' => 'tools/call',
        'params' => ['name' => 'agency_site_check', 'arguments' => []],
    ], $adminCtx);

    expect($all['result']['isError'])
        ->toBeFalse()
        ->and($all['result']['structuredContent']['summary'])
        ->toBe([
            'total' => 2,
            'healthy' => 1,
            'degraded' => 1,
            'down' => 0,
            'unknown' => 0,
        ])
        ->and($all['result']['structuredContent']['sites'])
        ->toHaveCount(2);
});
