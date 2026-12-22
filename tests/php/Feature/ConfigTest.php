<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Pterodactyl\Models\Permission;
use Pterodactyl\Tests\Integration\IntegrationTestCase;

require_once __DIR__.'/helpers.php';

uses(IntegrationTestCase::class, DatabaseTransactions::class);

/** @param array<string, string> $entries */
function jar(array $entries): string
{
    $path = tempnam(sys_get_temp_dir(), 'jar');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    array_walk($entries, fn (string $contents, string $name): bool => $zip->addFromString($name, $contents));
    $zip->close();
    $jar = (string) file_get_contents($path);
    unlink($path);

    return $jar;
}

beforeEach(function (): void {
    loadQuarry();
    $this->world = FakeWorld::start();
    [$this->user, $this->server] = $this->generateTestAccount();
    $this->start = function (string $egg, string $log): void {
        useEgg($this->server, $egg);
        $this->world->put('logs/latest.log', $log);
        $this->actingAs($this->user);
    };
    $this->config = fn (string $path) => $this->getJson("/api/client/servers/{$this->server->uuid}/extensions/quarry/content/config?path=".rawurlencode($path));
});

test('the settings of a plugin are in the folder with the name in its jar', function (): void {
    ($this->start)('Paper', PAPER_LOG);
    $this->world->put('plugins/EssentialsX-2.21.0.jar', jar(['plugin.yml' => "main: a.B\nname: Essentials # short\nversion: 2"]));
    $this->world->put('plugins/Essentials/config.yml', 'a: 1');
    $this->world->put('plugins/EssentialsX/config.yml', 'not this one');
    $this->world->put('plugins/new.jar', jar(['paper-plugin.yml' => 'name: "New"']));

    ($this->config)('plugins/EssentialsX-2.21.0.jar')->assertOk()->assertExactJson([['path' => 'plugins/Essentials', 'directory' => true]]);
    ($this->config)('plugins/new.jar')->assertOk()->assertExactJson([]);
});

test('the settings of a mod are found by its id, title or file name', function (string $jar, array $expected): void {
    ($this->start)('Fabric', FABRIC_LOG);
    $this->world->put('mods/one.jar', jar(['fabric.mod.json' => "{\n  \"schemaVersion\": 1,\n  \"id\": \"styledchat\",\n  \"depends\": {}\n}"]));
    $this->world->put('mods/create-fabric-6.0.8.jar.disabled', jar(['fabric.mod.json' => '{"id": "create", "name": "Create"}']));
    $this->world->put('mods/c2me-1.0.jar', 'not a zip');
    foreach (['styled-chat.json', 'create-client.toml', 'create/x.json', 'created.toml', 'c2me.toml', 'other.toml'] as $name) {
        $this->world->put("config/{$name}", '');
    }

    expect(($this->config)($jar)->assertOk()->json())->toEqualCanonicalizing($expected);
})->with([
    ['mods/one.jar', [['path' => 'config/styled-chat.json', 'directory' => false]]],
    ['mods/create-fabric-6.0.8.jar.disabled', [['path' => 'config/create-client.toml', 'directory' => false], ['path' => 'config/create', 'directory' => true]]],
    ['mods/c2me-1.0.jar', [['path' => 'config/c2me.toml', 'directory' => false]]],
]);

test('only installed files are looked at, by who may see files', function (): void {
    ($this->start)('Fabric', FABRIC_LOG);
    $this->world->put('server.properties', 'secret');
    ($this->config)('server.properties')->assertNotFound();
    ($this->config)('../x')->assertNotFound();

    $this->world->put('mods/a.jar', 'a');
    $account = fn (array $permissions) => $this->generateTestAccount($permissions);
    foreach ([[['ext.quarry.view'], 403], [['file.read'], 403], [['ext.quarry.view', 'file.read'], 200]] as [$permissions, $status]) {
        [$user, $server] = $account($permissions);
        useEgg($server, 'Fabric');
        $this->actingAs($user)->getJson("/api/client/servers/{$server->uuid}/extensions/quarry/content/config?path=mods/a.jar")->assertStatus($status);
    }
});
