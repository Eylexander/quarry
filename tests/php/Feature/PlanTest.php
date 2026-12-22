<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Pterodactyl\Tests\Integration\IntegrationTestCase;

require_once __DIR__.'/helpers.php';

uses(IntegrationTestCase::class, DatabaseTransactions::class);

beforeEach(function (): void {
    loadQuarry();
    $this->world = FakeWorld::start();
    [$this->user, $this->server] = $this->generateTestAccount();
    useEgg($this->server, 'Fabric');
    $this->url = "/api/client/servers/{$this->server->uuid}/extensions/quarry";
    $this->world->put('logs/latest.log', FABRIC_LOG);
    $this->actingAs($this->user);

    /** Puts the file of a published version on the server and lets Quarry scan it. */
    $this->install = function (string $version, string $suffix = ''): void {
        foreach ($this->world->versions as $hash => $published) {
            if ($published['id'] === $version) {
                $this->world->put("mods/{$version}.jar{$suffix}", $this->world->downloads[$published['files'][0]['url']]);
            }
        }
        $this->getJson("{$this->url}/content")->assertOk();
    };
    $this->plan = fn (array $input) => $this->postJson("{$this->url}/content/plan", $input);
    $this->ids = fn (array $input): array => ($this->plan)($input)->assertOk()->json('changes.*.version_id');
});

test('a plan installs what is required first, at any depth', function (): void {
    $this->world->release('lib', 'lib-1');
    $this->world->release('api', 'api-1', ['requires' => ['lib']]);
    $this->world->release('mod', 'mod-1', ['requires' => ['api'], 'number' => '5.0', 'contents' => 'twelve bytes']);

    $response = ($this->plan)(['project' => 'mod'])->assertOk();
    expect($response->json('changes.*.version_id'))->toBe(['lib-1', 'api-1', 'mod-1'])
        ->and($response->json('changes.2'))->toBe([
            'version_id' => 'mod-1', 'version' => '5.0', 'channel' => 'release', 'size' => 12,
            'project' => ['id' => 'mod', 'title' => 'Mod', 'icon' => 'https://cdn.modrinth.com/data/mod/icon.png', 'url' => 'https://modrinth.com/project/mod'],
            'replaces' => null, 'needed_by' => [],
        ])
        ->and($response->json('changes.1.needed_by'))->toBe(['Mod'])
        ->and($response->json('missing'))->toBe([])->and($response->json('conflicts'))->toBe([])->and($response->json('enable'))->toBe([]);
});

test('mods that require each other are installed once', function (): void {
    $this->world->release('a', 'a-1', ['requires' => ['b']]);
    $this->world->release('b', 'b-1', ['requires' => ['a']]);
    expect(($this->ids)(['project' => 'a']))->toBe(['b-1', 'a-1']);
});

test('a dependency that is installed stays as it is', function (): void {
    $this->world->release('api', 'api-1');
    $this->world->release('mod', 'mod-1', ['requires' => ['api']]);
    ($this->install)('api-1');
    expect(($this->ids)(['project' => 'mod']))->toBe(['mod-1']);
});

test('a dependency that is turned off is turned on', function (): void {
    $this->world->release('api', 'api-1');
    $this->world->release('mod', 'mod-1', ['requires' => ['api']]);
    ($this->install)('api-1', '.disabled');

    ($this->plan)(['project' => 'mod'])->assertOk()
        ->assertJsonPath('changes.*.version_id', ['mod-1'])
        ->assertJsonPath('enable', [['path' => 'mods/api-1.jar.disabled', 'title' => 'Api', 'needed_by' => ['Mod']]]);
});

test('a dependency on one exact version gets that version', function (): void {
    $this->world->release('api', 'api-1', ['channel' => 'beta']);
    $this->world->release('api', 'api-2', ['published' => '2026-02-01T00:00:00Z']);
    $this->world->release('mod', 'mod-1', ['requires' => [['project_id' => 'api', 'version_id' => 'api-1']]]);
    $this->world->release('odd', 'odd-1', ['requires' => [['version_id' => 'api-1']]]);
    expect(($this->ids)(['project' => 'mod']))->toBe(['api-1', 'mod-1'])
        ->and(($this->ids)(['project' => 'odd']))->toBe(['api-1', 'odd-1']);
});

test('an exact version that does not run here gives way to one that does', function (): void {
    $this->world->release('api', 'api-1', ['minecraft' => ['1.19']]);
    $this->world->release('api', 'api-2');
    $this->world->release('mod', 'mod-1', ['requires' => [['project_id' => 'api', 'version_id' => 'api-1']]]);
    expect(($this->ids)(['project' => 'mod']))->toBe(['api-2', 'mod-1']);
});

test('an installed dependency is updated only when it is older than the exact version asked for', function (): void {
    $this->world->release('api', 'api-1');
    $this->world->release('api', 'api-2', ['published' => '2026-02-01T00:00:00Z']);
    $this->world->release('new', 'new-1', ['requires' => [['project_id' => 'api', 'version_id' => 'api-2']]]);
    $this->world->release('old', 'old-1', ['requires' => [['project_id' => 'api', 'version_id' => 'api-1']]]);

    ($this->install)('api-1');
    ($this->plan)(['project' => 'new'])->assertJsonPath('changes.*.version_id', ['api-2', 'new-1'])
        ->assertJsonPath('changes.0.replaces', 'api-1');

    unset($this->world->files['mods/api-1.jar']);
    ($this->install)('api-2');
    expect(($this->ids)(['project' => 'old']))->toBe(['old-1']);
});

test('what cannot be found is named, and the rest can still be installed', function (): void {
    $this->world->release('gone', 'gone-1', ['minecraft' => ['1.12']]);
    $this->world->release('mod', 'mod-1', ['requires' => ['gone', ['file_name' => 'external.jar']]]);

    ($this->plan)(['project' => 'mod'])->assertOk()
        ->assertJsonPath('changes.*.version_id', ['mod-1'])
        ->assertJsonPath('missing', [
            ['title' => 'Gone', 'url' => 'https://modrinth.com/project/gone', 'blocked' => false, 'needed_by' => ['Mod']],
            ['title' => 'external.jar', 'url' => null, 'blocked' => false, 'needed_by' => ['Mod']],
        ]);
});

test('conflicts are found in both directions', function (): void {
    $this->world->release('sodium', 'sodium-1');
    $this->world->release('hater', 'hater-1', ['conflicts' => ['optifab']]);
    ($this->install)('sodium-1');
    ($this->install)('hater-1');
    $this->world->release('optifab', 'optifab-1', ['conflicts' => ['sodium', 'absent']]);

    ($this->plan)(['project' => 'optifab'])->assertOk()->assertJsonPath('conflicts', [
        ['title' => 'Optifab', 'with' => 'Sodium'],
        ['title' => 'Hater', 'with' => 'Optifab'],
    ]);
});

test('a mod that is turned off conflicts with nothing', function (): void {
    $this->world->release('sodium', 'sodium-1');
    ($this->install)('sodium-1', '.disabled');
    $this->world->release('optifab', 'optifab-1', ['conflicts' => ['sodium']]);
    ($this->plan)(['project' => 'optifab'])->assertJsonPath('conflicts', []);
});

test('another version of an installed mod replaces it', function (): void {
    $this->world->release('mod', 'mod-1', ['number' => '1.0']);
    $this->world->release('mod', 'mod-2', ['number' => '2.0', 'published' => '2026-02-01T00:00:00Z']);
    ($this->install)('mod-2');

    ($this->plan)(['versions' => ['mod-1']])->assertOk()
        ->assertJsonPath('changes.0.version', '1.0')
        ->assertJsonPath('changes.0.replaces', '2.0');
    ($this->plan)(['versions' => ['mod-2']])->assertOk()->assertJsonPath('changes', []);
});

test('several versions are planned together', function (): void {
    $this->world->release('api', 'api-1');
    $this->world->release('a', 'a-1', ['requires' => ['api']]);
    $this->world->release('b', 'b-1', ['requires' => ['api']]);
    ($this->plan)(['versions' => ['a-1', 'b-1']])->assertOk()
        ->assertJsonPath('changes.*.version_id', ['api-1', 'a-1', 'b-1'])
        ->assertJsonPath('changes.0.needed_by', ['A', 'B']);
});

test('stable versions are preferred', function (): void {
    $this->world->release('mod', 'mod-1');
    $this->world->release('mod', 'mod-2', ['channel' => 'beta', 'published' => '2026-02-01T00:00:00Z']);
    expect(($this->ids)(['project' => 'mod']))->toBe(['mod-1']);
});

test('on Quilt, the Quilted libraries stand in for the Fabric ones', function (): void {
    useEgg($this->server, 'Quilt');
    $this->world->put('logs/latest.log', '[12:00:00] [main/INFO]: Loading Minecraft 1.20.1 with Quilt Loader 0.26.0');
    $this->world->release('qvIfYCYJ', 'qsl-1', ['loaders' => ['quilt']]);
    $this->world->release('P7dR8mSH', 'fapi-1');
    $this->world->release('mod', 'mod-1', ['requires' => ['P7dR8mSH']]);
    expect(($this->ids)(['project' => 'mod']))->toBe(['fapi-1', 'mod-1']);

    ($this->install)('qsl-1');
    expect(($this->ids)(['project' => 'mod']))->toBe(['mod-1']);
});

test('what does not run here is refused', function (): void {
    $this->world->release('mod', 'mod-1', ['minecraft' => ['1.12']]);
    ($this->plan)(['project' => 'mod'])->assertUnprocessable();
    ($this->plan)(['versions' => ['mod-1']])->assertUnprocessable();
    ($this->plan)(['versions' => ['nothing']])->assertUnprocessable();
    ($this->plan)(['project' => 'nothing'])->assertNotFound();
    ($this->plan)([])->assertUnprocessable();
});

test('planning waits until every file is identified', function (): void {
    $this->world->release('mod', 'mod-1');
    $this->world->put('mods/a.jar', 'one');
    $this->world->modrinthDown = true;
    $this->getJson("{$this->url}/content")->assertOk();
    $this->world->modrinthDown = false;
    ($this->plan)(['project' => 'mod'])->assertStatus(409);
});

test('planning needs the content permission', function (): void {
    [$user, $server] = $this->generateTestAccount(['ext.quarry.view']);
    useEgg($server, 'Fabric');
    $this->actingAs($user)->postJson("/api/client/servers/{$server->uuid}/extensions/quarry/content/plan", ['project' => 'mod'])->assertForbidden();
});
