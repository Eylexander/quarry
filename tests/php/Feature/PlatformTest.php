<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Tests\Integration\IntegrationTestCase;

require_once __DIR__.'/helpers.php';

uses(IntegrationTestCase::class, DatabaseTransactions::class);

beforeEach(function (): void {
    loadQuarry();
    $this->world = FakeWorld::start();
    [$this->user, $this->server] = $this->generateTestAccount();
    $this->url = "/api/client/servers/{$this->server->uuid}/extensions/quarry/platform";
    $this->actingAs($this->user);
});

test('the log wins over the egg', function (): void {
    useEgg($this->server, 'Paper');
    $this->world->put('logs/latest.log', FABRIC_LOG);

    $this->getJson($this->url)->assertOk()->assertExactJson([
        'supported' => true, 'software' => 'fabric', 'label' => 'Fabric', 'minecraft' => '1.20.1', 'folder' => 'mods', 'manual' => false,
    ]);
});

test('a Velocity proxy is not supported although its egg has the eula feature', function (): void {
    useEgg($this->server, 'My proxy', ['eula', 'java_version']);
    $this->world->put('logs/latest.log', '[05:00:35] [main/INFO] [com.velocitypowered.proxy.VelocityServer]: Booting up Velocity 4.3.2-SNAPSHOT (git-729046f5-b59)...');

    $this->getJson($this->url)->assertOk()->assertJsonPath('supported', false);
});

test('servers of other games are never read', function (): void {
    useEgg($this->server, 'MariaDB', []);

    $this->getJson($this->url)->assertOk()->assertJsonPath('supported', false);
    expect($this->world->reads)->toBe([]);
});

test('the last known version survives a log without one, a stopped node and a cache reset', function (): void {
    useEgg($this->server, 'Fabric');
    $this->world->put('logs/latest.log', FABRIC_LOG);
    $this->getJson($this->url)->assertJsonPath('minecraft', '1.20.1');

    Cache::flush();
    $this->world->put('logs/latest.log', 'nothing');
    $this->getJson($this->url)->assertJsonPath('minecraft', '1.20.1');

    Cache::flush();
    $this->world->wingsDown = true;
    $this->getJson($this->url)->assertOk()->assertJsonPath('minecraft', '1.20.1');
});

test('changing the egg forgets the stored version', function (): void {
    useEgg($this->server, 'Fabric');
    $this->world->put('logs/latest.log', FABRIC_LOG);
    $this->getJson($this->url);

    Cache::flush();
    useEgg($this->server, 'Paper');
    unset($this->world->files['logs/latest.log']);
    $this->getJson($this->url)->assertJsonPath('software', 'paper')->assertJsonPath('minecraft', null);
});

test('the user can name the version until the log does', function (): void {
    useEgg($this->server, 'Fabric');
    $this->getJson($this->url)->assertJsonPath('minecraft', null);

    $this->putJson($this->url, ['minecraft' => 'latest'])->assertUnprocessable();
    $this->putJson($this->url, ['minecraft' => '1.21.4'])->assertOk()->assertJsonPath('minecraft', '1.21.4')->assertJsonPath('manual', true);
    $this->getJson($this->url)->assertJsonPath('minecraft', '1.21.4');

    Cache::flush();
    $this->world->put('logs/latest.log', FABRIC_LOG);
    $this->getJson($this->url)->assertJsonPath('minecraft', '1.20.1')->assertJsonPath('manual', false);
});
