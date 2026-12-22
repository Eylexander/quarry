<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Tests\Integration\IntegrationTestCase;
use Quarry\Models\ContentFile;

require_once __DIR__.'/helpers.php';

uses(IntegrationTestCase::class, DatabaseTransactions::class);

beforeEach(function (): void {
    loadQuarry();
    $this->world = FakeWorld::start();
    [$this->user, $this->server] = $this->generateTestAccount();
    useEgg($this->server, 'Fabric');
    $this->url = "/api/client/servers/{$this->server->uuid}/extensions/quarry";
    $this->world->put('logs/latest.log', FABRIC_LOG);
    Extensions::settings('quarry')->set('curseforge_key', 'secret-key');
    $this->items = fn (): array => $this->actingAs($this->user)->getJson("{$this->url}/content")->assertOk()->json('items');
    $this->plan = fn (array $input): array => $this->actingAs($this->user)->postJson("{$this->url}/content/plan", $input)->assertOk()->json();
    $this->apply = fn (string ...$versions) => $this->actingAs($this->user)->postJson("{$this->url}/content/apply", ['versions' => $versions])->assertStatus(202);
});

test('without a key CurseForge is not offered or asked', function (): void {
    Extensions::settings('quarry')->set('curseforge_key', '');
    $this->world->put('mods/private.jar', 'private');
    $this->actingAs($this->user)->getJson("{$this->url}/content")->assertOk()->assertJsonPath('sources', ['modrinth']);
    expect(($this->items)()[0]['status'])->toBe('unknown');
    $this->getJson("{$this->url}/browse?source=curseforge")->assertStatus(422);
    $this->postJson("{$this->url}/content/plan", ['project' => 'cf-5'])->assertNotFound();
    expect($this->world->cfRequests)->toBe([]);
});

test('a search finds what runs on this server', function (): void {
    $this->world->cfMod(5, 'Cool Mod');
    $this->world->cfMod(6, 'Closed Mod', ['allowModDistribution' => false]);

    $this->actingAs($this->user)->getJson("{$this->url}/browse?source=curseforge&query=cool&sort=updated&page=3")->assertOk()->assertExactJson([
        'items' => [
            ['id' => 'cf-5', 'title' => 'Cool Mod', 'description' => 'About Cool Mod', 'author' => 'someone', 'downloads' => 12, 'icon' => 'https://media.forgecdn.net/5.png', 'url' => 'https://www.curseforge.com/minecraft/mc-mods/cool-mod', 'blocked' => false],
            ['id' => 'cf-6', 'title' => 'Closed Mod', 'description' => 'About Closed Mod', 'author' => 'someone', 'downloads' => 12, 'icon' => 'https://media.forgecdn.net/6.png', 'url' => 'https://www.curseforge.com/minecraft/mc-mods/closed-mod', 'blocked' => true],
        ],
        'page' => 3, 'per_page' => 20, 'total' => 10_000,
    ]);
    parse_str((string) parse_url($this->world->cfRequests[0]->url(), PHP_URL_QUERY), $sent);
    expect($sent)->toEqual(['gameId' => '432', 'classId' => '6', 'gameVersion' => '1.20.1', 'modLoaderType' => '4', 'searchFilter' => 'cool', 'sortField' => '3', 'sortOrder' => 'desc', 'index' => '40', 'pageSize' => '20'])
        ->and($this->world->modrinthRequests)->toBe([]);
});

test('a refused key is reported as such', function (): void {
    $this->world->cfStatus = 403;
    $response = $this->actingAs($this->user)->getJson("{$this->url}/browse?source=curseforge")->assertStatus(502);
    expect($response->json('errors.0.detail'))->toContain('API key');
});

test('a mod is installed with what it needs', function (): void {
    $this->world->cfMod(5, 'Cool Mod');
    $this->world->cfMod(7, 'Cool Lib');
    $this->world->cfFile(5, 5001, 'cool mod-1.0.jar', ['requires' => [7]]);
    $this->world->cfFile(5, 5002, 'cool-forge-1.0.jar', ['gameVersions' => ['1.20.1', 'Forge'], 'fileDate' => '2026-03-01T00:00:00Z']);
    $this->world->cfFile(7, 7001, 'coollib-2.0.jar');

    $plan = ($this->plan)(['project' => 'cf-5']);
    expect(array_column($plan['changes'], 'version_id'))->toBe(['cf-7001', 'cf-5001'])
        ->and($plan['changes'][0]['needed_by'])->toBe(['Cool Mod'])->and($plan['missing'])->toBe([]);

    ($this->apply)('cf-7001', 'cf-5001');
    expect($this->world->in('mods'))->toBe(['mods/cool mod-1.0.jar' => 'contents of 5001', 'mods/coollib-2.0.jar' => 'contents of 7001']);
    $items = ($this->items)();
    expect(array_column($items, 'status'))->toBe(['known', 'known'])
        ->and($items[0]['needed_by'])->toBe(['Cool Mod'])
        ->and($items[1]['project'])->toBe(['id' => 'cf-5', 'title' => 'Cool Mod', 'icon' => 'https://media.forgecdn.net/5.png', 'url' => 'https://www.curseforge.com/minecraft/mc-mods/cool-mod']);
});

test('a download through the panel is checked', function (): void {
    $this->world->pullDisabled = true;
    $this->world->cfMod(5, 'Cool Mod');
    $this->world->cfFile(5, 5001, 'cool-1.0.jar');
    ($this->apply)('cf-5001');
    expect($this->world->files)->toHaveKey('mods/cool-1.0.jar');

    $this->world->cfFile(5, 5002, 'cool-1.1.jar');
    $this->world->downloads['https://mediafilez.forgecdn.net/files/5/2/cool-1.1.jar'] = 'contents of 6666';
    ($this->apply)('cf-5002');
    expect($this->getJson("{$this->url}/content")->json('change.error'))->toContain('not the file that was published')
        ->and(array_keys($this->world->in('mods')))->toBe(['mods/cool-1.0.jar']);
});

test('files that Modrinth does not have are looked up on CurseForge', function (): void {
    $this->world->publish('on both', 'lith', 'Lithium', '1.0');
    $this->world->cfMod(5, 'Cool Mod');
    $this->world->cfMod(8, 'Lithium');
    $this->world->cfFile(5, 5001, 'cool-1.0.jar', ['contents' => "cool \n contents"]);
    $this->world->cfFile(8, 8001, 'lithium.jar', ['contents' => 'on both']);
    $this->world->put('mods/a.jar', "cool \n contents");
    $this->world->put('mods/b.jar', 'on both');
    $this->world->put('mods/c.jar', 'private');
    ($this->items)();

    $found = array_column(array_map(fn (array $item): array => [$item['name'], $item['status'], $item['project']['id'] ?? null], ($this->items)()), null, 0);
    expect($found['a.jar'])->toBe(['a.jar', 'known', 'cf-5'])->and($found['b.jar'])->toBe(['b.jar', 'known', 'lith'])->and($found['c.jar'])->toBe(['c.jar', 'unknown', null]);

    $asked = count($this->world->cfRequests);
    ($this->items)();
    expect($this->world->cfRequests)->toHaveCount($asked);
});

test('files are looked up again once there is a key', function (): void {
    Extensions::settings('quarry')->set('curseforge_key', '');
    $this->world->cfMod(5, 'Cool Mod');
    $this->world->cfFile(5, 5001, 'cool-1.0.jar', ['contents' => 'cool']);
    $this->world->put('mods/a.jar', 'cool');
    ($this->items)();
    expect(($this->items)()[0]['status'])->toBe('unknown');

    Extensions::settings('quarry')->set('curseforge_key', 'secret-key');
    ($this->items)();
    expect(($this->items)()[0]['project']['id'])->toBe('cf-5');
});

test('everything else goes on while CurseForge is away', function (): void {
    $this->world->cfStatus = 503;
    $this->world->release('lith', 'lith-1');
    $this->world->put('mods/a.jar', 'private');
    ($this->items)();
    $this->getJson("{$this->url}/content")->assertJsonPath('scan', ['remaining' => 0, 'error' => 'curseforge']);
    expect(($this->plan)(['project' => 'lith'])['changes'])->toHaveCount(1);
});

test('updates come from the same place, and no less stable', function (): void {
    $this->world->cfMod(5, 'Cool Mod');
    $this->world->cfFile(5, 5001, 'cool-1.0.jar');
    ($this->apply)('cf-5001');
    $this->world->cfFile(5, 5002, 'cool-1.1.jar', ['fileDate' => '2026-02-01T00:00:00Z']);
    $this->world->cfFile(5, 5003, 'cool-1.2-beta.jar', ['fileDate' => '2026-03-01T00:00:00Z', 'releaseType' => 2]);
    $this->world->cfFile(5, 5004, 'cool-1.3-forge.jar', ['fileDate' => '2026-04-01T00:00:00Z', 'gameVersions' => ['1.20.1', 'Forge']]);

    $this->getJson("{$this->url}/content/updates")->assertOk()->assertExactJson([['path' => 'mods/cool-1.0.jar', 'version_id' => 'cf-5002', 'version' => 'cool-1.1']]);
    ($this->apply)('cf-5002');
    expect($this->world->in('mods'))->toBe(['mods/cool-1.1.jar' => 'contents of 5002']);
});

test('what may only be downloaded by hand is pointed to', function (): void {
    $this->world->cfMod(5, 'Cool Mod');
    $this->world->cfMod(6, 'Closed Lib', ['allowModDistribution' => false]);
    $this->world->cfFile(5, 5001, 'cool-1.0.jar', ['requires' => [6]]);
    $this->world->cfFile(6, 6001, 'closed-1.0.jar', ['contents' => 'closed', 'blocked' => true]);
    $page = 'https://www.curseforge.com/minecraft/mc-mods/closed-lib/files/';

    expect(($this->plan)(['project' => 'cf-5'])['missing'])->toBe([['title' => 'Closed Lib', 'url' => $page.'6001', 'blocked' => true, 'needed_by' => ['Cool Mod']]]);
    $response = $this->postJson("{$this->url}/content/plan", ['project' => 'cf-6'])->assertStatus(422);
    expect($response->json('errors.0.detail'))->toContain('Download it there')
        ->and($this->postJson("{$this->url}/content/apply", ['versions' => ['cf-6001']])->status())->toBe(422);

    // Once it was added, it is recognised and its updates are pointed to as well.
    $this->world->put('mods/closed-1.0.jar', 'closed');
    ($this->items)();
    expect(($this->items)()[0]['project']['id'])->toBe('cf-6')->and(($this->plan)(['project' => 'cf-5'])['missing'])->toBe([]);
    $this->world->cfFile(6, 6002, 'closed-1.1.jar', ['blocked' => true, 'fileDate' => '2026-02-01T00:00:00Z']);
    $this->getJson("{$this->url}/content/updates")->assertExactJson([['path' => 'mods/closed-1.0.jar', 'version_id' => 'cf-6002', 'version' => 'closed-1.1', 'url' => $page.'6002']]);
});

test('a mod that is installed from the other site is not installed twice', function (): void {
    $this->world->project('fapi', 'Fabric API');
    $this->world->release('fapi', 'fapi-1', ['file' => 'fabric-api-0.90.jar', 'published' => '2026-01-01T00:00:00Z']);
    $this->world->cfMod(306612, 'Fabric API (Fabric)');
    $this->world->cfFile(306612, 9001, 'fabric-api-0.92.jar', ['fileDate' => '2026-05-01T00:00:00Z']);
    $this->world->cfMod(5, 'Cool Mod');
    $this->world->cfFile(5, 5001, 'cool-1.0.jar', ['requires' => [306612]]);
    ($this->apply)('fapi-1');

    $plan = ($this->plan)(['project' => 'cf-5']);
    expect(array_column($plan['changes'], 'version_id'))->toBe(['cf-5001']);
    ($this->apply)('cf-5001');
    expect(collect(($this->items)())->firstWhere('name', 'fabric-api-0.90.jar')['needed_by'])->toBe(['Cool Mod']);

    // Asked for by name, it takes the other's place.
    expect(($this->plan)(['project' => 'cf-306612'])['changes'][0]['replaces'])->toBe('fapi-1');
    ($this->apply)('cf-9001');
    expect(array_keys($this->world->in('mods')))->toBe(['mods/cool-1.0.jar', 'mods/fabric-api-0.92.jar']);

    // And the other way round.
    $this->world->release('lith', 'lith-1', ['requires' => ['fapi']]);
    expect(array_column(($this->plan)(['project' => 'lith'])['changes'], 'version_id'))->toBe(['lith-1']);
});

test('a dependency that is turned off is turned on, whichever site it is from', function (): void {
    $this->world->project('fapi', 'Fabric API');
    $this->world->release('fapi', 'fapi-1', ['file' => 'fabric-api-0.90.jar']);
    ($this->apply)('fapi-1');
    $this->postJson("{$this->url}/content/toggle", ['path' => 'mods/fabric-api-0.90.jar', 'enabled' => false])->assertSuccessful();
    $this->world->cfMod(306612, 'Fabric API');
    $this->world->cfMod(5, 'Cool Mod');
    $this->world->cfFile(5, 5001, 'cool-1.0.jar', ['requires' => [306612]]);

    expect(($this->plan)(['project' => 'cf-5'])['enable'])->toBe([['path' => 'mods/fabric-api-0.90.jar.disabled', 'title' => 'Fabric API', 'needed_by' => ['Cool Mod']]]);
});

test('plugins are found by their kind, as they name no loader', function (): void {
    useEgg($this->server, 'Paper');
    $this->world->put('logs/latest.log', '[05:00:41] [ServerMain/INFO]: [bootstrap] Loading Paper 1.21.4-232-ver/1.21.4@12d8fe0 (2025-06-09T10:15:42Z) for Minecraft 1.21.4');
    $this->world->cfMod(5, 'Cool Plugin', ['classId' => 5]);
    $this->world->cfFile(5, 5001, 'CoolPlugin.jar', ['gameVersions' => ['1.21.4']]);
    $this->world->cfMod(6, 'Old Mod');
    $this->world->cfFile(6, 6001, 'OldMod.jar', ['gameVersions' => ['1.21.4']]);

    expect(($this->plan)(['project' => 'cf-5'])['changes'][0]['version_id'])->toBe('cf-5001');
    $this->postJson("{$this->url}/content/plan", ['project' => 'cf-6'])->assertStatus(422);
    ($this->apply)('cf-5001');
    expect($this->world->files)->toHaveKey('plugins/CoolPlugin.jar')
        ->and($this->getJson("{$this->url}/content/updates")->assertOk()->json())->toBe([]);
});

test('the key never leaves the panel again', function (): void {
    $this->user->forceFill(['root_admin' => true])->save();
    $response = $this->actingAs($this->user)->getJson('/api/admin/extensions/quarry/settings')->assertOk();
    expect($response->getContent())->toContain('curseforge_key')->not->toContain('secret-key');
});
