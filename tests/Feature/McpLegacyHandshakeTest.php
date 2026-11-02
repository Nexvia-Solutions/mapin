<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Laravel\Mcp\Server\Contracts\Transport;
use Mapin\Mcp\MapinServer;
use Mapin\Support\PackageVersion;

/**
 * Mapin relies on laravel/mcp's own support for classic MCP clients: the `initialize` handshake,
 * `ping`, and requests that carry no `_meta.protocolVersion` of their own. That support is native
 * since laravel/mcp 1.0.0. These tests drive raw JSON-RPC through the real handle() path, which
 * MapinServer::tool() (used by every other MCP test in this suite) bypasses entirely, so a future
 * laravel/mcp release that quietly drops it fails here instead of in a user's client.
 *
 * Until 0.2.4 Mapin carried its own shim for this, because the only laravel/mcp release then,
 * 1.0.0-beta.1, rejected `initialize` outright (SPEC.md sections 1.19 and 1.23). 1.0.0 made the
 * shim redundant and it was removed (SPEC.md section 1.25). This transport records what the
 * server sends so the assertions can read it.
 */
final class RecordingTransport implements Transport
{
    /** @var list<array<string,mixed>> */
    public array $sent = [];

    public function onReceive(Closure $handler): void {}

    public function send(string $message): void
    {
        $this->sent[] = json_decode($message, true);
    }

    public function run() {}

    public function stream(Closure $stream): void {}
}

function mapinDriveMcpSession(RecordingTransport $transport): MapinServer
{
    $server = app()->make(MapinServer::class, ['transport' => $transport]);
    $server->start();

    return $server;
}

beforeEach(function () {
    mapinCopyPhase2Fixtures($this->app);
    Artisan::call('mapin:build', ['--full' => true]);
});

afterEach(function () {
    mapinCleanupPhase2Fixtures($this->app);
});

it('answers a classic initialize handshake', function () {
    $transport = new RecordingTransport;
    $server = mapinDriveMcpSession($transport);

    $server->handle(json_encode([
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => [],
            'clientInfo' => ['name' => 'test-client', 'version' => '0.0.1'],
        ],
    ]));

    expect($transport->sent)->toHaveCount(1);
    $result = $transport->sent[0]['result'];
    expect($result['protocolVersion'])->toBe('2025-06-18')
        ->and($result['serverInfo']['name'])->toBe('Mapin')
        ->and($result)->toHaveKey('capabilities')
        ->and($result)->toHaveKey('instructions');
});

it('lets a full legacy session through - initialize, the initialized notification, then tools/list with no per-request _meta', function () {
    // A classic client negotiates once and never sends _meta.protocolVersion again for the rest of
    // the session (that is what MCP 2026-07-28 replaced), so tools/list here carries none on purpose.
    $transport = new RecordingTransport;
    $server = mapinDriveMcpSession($transport);

    $server->handle(json_encode([
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
        'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1.0']],
    ]));
    $server->handle(json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']));
    $server->handle(json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']));

    // The notification carries no id and produces no response of its own - only the two real
    // requests (initialize, tools/list) do.
    expect($transport->sent)->toHaveCount(2);
    expect($transport->sent[1]['result']['tools'])->not->toBeEmpty();
    expect($transport->sent[1])->not->toHaveKey('error');
});

it('answers ping, which clients send to check the server is still alive', function () {
    // Under laravel/mcp 1.0.0-beta.1 this came back as "method not found".
    $transport = new RecordingTransport;
    $server = mapinDriveMcpSession($transport);

    $server->handle(json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'ping']));

    expect($transport->sent)->toHaveCount(1);
    expect($transport->sent[0])->not->toHaveKey('error')
        ->and($transport->sent[0])->toHaveKey('result')
        ->and($transport->sent[0]['id'])->toBe(7);
});

it('treats a legacy request carrying _meta for something else (e.g. a progress token) as legacy too, not as a modern one missing protocolVersion', function () {
    // A real client's tools/call carries a non-empty _meta (a progressToken, here) with no
    // protocolVersion in it. _meta is a general-purpose bag, not something 2026-07-28 introduced, so
    // that is still a classic request. Mapin's own first attempt at this got it wrong (SPEC.md 1.23);
    // laravel/mcp's isLegacy() now draws the same line.
    $transport = new RecordingTransport;
    $server = mapinDriveMcpSession($transport);

    $server->handle(json_encode([
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => [
            'name' => 'stats',
            'arguments' => [],
            '_meta' => ['progressToken' => 'abc123'],
        ],
    ]));

    expect($transport->sent)->toHaveCount(1);
    expect($transport->sent[0])->not->toHaveKey('error');
    expect($transport->sent[0]['result']['structuredContent']['found'])->toBeTrue();
});

it('still enforces _meta.protocolVersion strictly for a modern MCP 2026-07-28 request - the legacy relaxation never leaks into that path', function () {
    $transport = new RecordingTransport;
    $server = mapinDriveMcpSession($transport);

    $server->handle(json_encode([
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
        'params' => ['_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '1999-01-01',
            'io.modelcontextprotocol/clientCapabilities' => [],
        ]],
    ]));

    expect($transport->sent)->toHaveCount(1);
    expect($transport->sent[0]['error']['message'])->toBe('Unsupported protocol version');
});

it('reports the installed package version in the MCP serverInfo instead of laravel/mcp\'s 0.0.1', function () {
    $transport = new RecordingTransport;
    $server = mapinDriveMcpSession($transport);
    $server->handle(json_encode([
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
        'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1']],
    ]));

    $version = $transport->sent[0]['result']['serverInfo']['version'];
    expect($version)->not->toBe('0.0.1')->and($version)->toBe(PackageVersion::current());
});
