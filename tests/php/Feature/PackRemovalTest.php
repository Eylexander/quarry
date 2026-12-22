<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Sleep;
use Pterodactyl\Contracts\Backups\RestoresBackupStatuses;
use Pterodactyl\Models\Backup;
use Pterodactyl\Tests\Integration\IntegrationTestCase;

require_once __DIR__.'/helpers.php';

uses(IntegrationTestCase::class, DatabaseTransactions::class);

beforeEach(function (): void {
    loadQuarry();
    Sleep::fake(syncWithCarbon: true);
    $this->world = FakeWorld::start();
    [$this->user, $this->server] = $this->generateTestAccount();
    useEgg($this->server, 'Fabric');
    $this->server->forceFill(['backup_limit' => 5])->save();
    config(['backups.throttles.period' => 0]);
    $this->url = "/api/client/servers/{$this->server->uuid}/extensions/quarry";
    $this->world->put('logs/latest.log', FABRIC_LOG);
    $this->actingAs($this->user);

    $this->world->release('lithium', 'lithium-1', ['contents' => 'lithium one']);
    $this->world->release('lib', 'lib-1', ['contents' => 'lib one']);
    $this->content = fn () => $this->getJson("{$this->url}/content")->assertOk();
    $this->install = function (string $version, ?array $keep = null): void {
        $input = ['version' => $version, 'keep' => $keep];
        $fingerprint = $this->postJson("{$this->url}/packs/plan", $input)->assertOk()->json('fingerprint');
        $this->postJson("{$this->url}/packs/apply", [...$input, 'without_backup' => false, 'fingerprint' => $fingerprint])->assertAccepted();
        ($this->content)()->assertJsonPath('change.status', 'done');
        ($this->content)()->assertJsonPath('scan.remaining', 0);
    };
    $this->plan = fn () => $this->postJson("{$this->url}/packs/removal/plan")->assertOk();
    $this->remove = fn () => $this->postJson("{$this->url}/packs/removal", ['without_backup' => false, 'fingerprint' => ($this->plan)()->json('fingerprint')]);
});
afterEach(fn () => Carbon\Carbon::setTestNow());

test('removing a pack takes away what it brought, after a backup, and leaves the rest', function (): void {
    $this->world->put('mods/mine.jar', 'mine');
    $this->world->put('mods/off.jar', 'off');
    ($this->content)();
    $this->world->pack('mypack', 'pack-1', [['mods/lithium.jar', 'lithium one'], ['mods/unknown.jar', 'unknown'], ['datapacks/terrain.zip', 'terrain']],
        ['overrides/config/same.toml' => 'pack', 'overrides/config/edited.toml' => 'pack', 'overrides/server.properties' => 'motd=pack', 'overrides/mods/own.jar' => 'own']);
    ($this->install)('pack-1', ['mods/mine.jar']);
    $this->world->put('config/edited.toml', 'mine');
    $this->world->put('config/other.toml', 'made by a mod');
    $this->world->put('mods/unknown.jar.disabled', 'unknown');
    unset($this->world->files['mods/unknown.jar']);
    ($this->content)();
    $this->world->changes = [];

    $plan = ($this->plan)()->assertJsonPath('project.title', 'Mypack')->assertJsonPath('version', 'pack-1')->assertJsonPath('needed', [])
        ->assertJsonPath('stopped', true)->assertJsonPath('backup', true);
    expect($plan->json('removed'))->toEqualCanonicalizing(['Lithium', 'mods/unknown.jar', 'mods/own.jar', 'datapacks/terrain.zip', 'config/same.toml'])
        ->and($plan->json('kept'))->toEqualCanonicalizing(['config/edited.toml', 'server.properties'])
        ->and($this->world->changes)->toBe([]);

    ($this->remove)()->assertAccepted()->assertJsonPath('removes', true);
    ($this->content)()->assertJsonPath('change.status', 'done')->assertJsonPath('change.error', null)->assertJsonPath('pack', null)->assertJsonPath('restart', false);
    expect($this->world->in('mods', 'config', 'datapacks', '.quarry-pack', '.quarry-old'))->toBe([
        'config/edited.toml' => 'mine', 'config/other.toml' => 'made by a mod', 'mods/mine.jar' => 'mine', 'mods/off.jar.disabled' => 'off',
    ])
        ->and($this->world->files['server.properties'])->toBe('motd=pack')
        ->and($this->world->backups)->toHaveCount(2)
        ->and(Backup::query()->latest('id')->value('name'))->toBe('Before removing Mypack pack-1');

    // It can be installed again as if it had never been there.
    $this->postJson("{$this->url}/packs/plan", ['version' => 'pack-1'])->assertOk()->assertJsonPath('added', ['Lithium', 'unknown.jar', 'terrain.zip']);
});

test('mods of the pack that were updated since are removed too', function (): void {
    $this->world->pack('mypack', 'pack-1', [['mods/lithium-1.jar', 'lithium one']]);
    $this->world->release('lithium', 'lithium-2', ['contents' => 'lithium two']);
    ($this->install)('pack-1');
    unset($this->world->files['mods/lithium-1.jar']);
    $this->world->put('mods/lithium-2.jar', 'lithium two');
    ($this->content)();

    ($this->plan)()->assertJsonPath('removed', ['Lithium'])->assertJsonPath('kept', []);
    ($this->remove)()->assertAccepted();
    expect($this->world->in('mods'))->toBe([]);
});

test('mods of the pack that other mods need stay', function (): void {
    $this->world->release('mine', 'mine-1', ['contents' => 'mine', 'requires' => ['lib']]);
    $this->world->pack('mypack', 'pack-1', [['mods/lithium.jar', 'lithium one'], ['mods/lib.jar', 'lib one']]);
    ($this->install)('pack-1');
    $this->world->put('mods/mine.jar', 'mine');
    ($this->content)();

    ($this->plan)()->assertJsonPath('removed', ['Lithium'])->assertJsonPath('needed', ['Lib']);
    ($this->remove)()->assertAccepted();
    expect(array_keys($this->world->in('mods')))->toBe(['mods/lib.jar', 'mods/mine.jar']);
});

test('a world that came with a pack is never taken apart', function (): void {
    $this->server->forceFill(['backup_limit' => 20])->save();
    $this->world->pack('mypack', 'pack-1', [], ['overrides/world/level.dat' => 'level', 'overrides/world/region/r.0.0.mca' => 'region', 'overrides/config/a' => 'a']);
    $this->world->pack('mypack', 'pack-2', [], ['overrides/world/level.dat' => 'level', 'overrides/world/region/r.0.0.mca' => 'region', 'overrides/config/a' => 'b']);
    $this->world->pack('other', 'other-1', [['mods/lithium.jar', 'lithium one']]);
    $world = ['world/level.dat' => 'played', 'world/region/r.0.0.mca' => 'region'];
    ($this->install)('pack-1');
    // The player has not been in every region.
    $this->world->put('world/level.dat', 'played');

    ($this->install)('pack-2');
    expect($this->world->in('world'))->toBe($world, 'after an update');
    ($this->install)('pack-1');
    ($this->install)('other-1');
    expect($this->world->in('world'))->toBe($world, 'after another pack');

    foreach (array_keys($world) as $path) {
        unset($this->world->files[$path]);
    }
    ($this->install)('pack-1');
    ($this->plan)()->assertJsonPath('kept', ['world/'])->assertJsonPath('removed', ['config/a']);
    ($this->remove)()->assertAccepted();
    expect(array_keys($this->world->in('world', 'config')))->toBe(array_keys($world), 'after removal');
});

test('when removing fails, everything is put back, and it can be tried again', function (): void {
    $this->world->pack('mypack', 'pack-1', [['mods/lithium.jar', 'lithium one']], ['overrides/config/a.toml' => 'a']);
    ($this->install)('pack-1');
    $before = $this->world->in('mods', 'config');
    $this->world->changes = [];
    // After the files were moved aside, the job is told that a file is still there.
    $this->world->afterChange = function (string $change): void {
        if (str_starts_with($change, 'rename')) {
            $this->world->afterChange = null;
            $this->world->put('mods/lithium.jar', 'lithium one');
            unset($this->world->files['.quarry-old/mods/lithium.jar']);
        }
    };
    ($this->remove)()->assertAccepted();
    ($this->content)()->assertJsonPath('change.status', 'failed')->assertJsonPath('change.removes', true)->assertJsonPath('pack.version', 'pack-1');
    expect($this->world->in('mods', 'config', '.quarry-old'))->toBe($before);

    $this->postJson("{$this->url}/content/change/retry")->assertAccepted();
    ($this->content)()->assertJsonPath('change.status', 'done')->assertJsonPath('pack', null);
    expect($this->world->in('mods', 'config', '.quarry-old'))->toBe([]);
});

test('restoring the backup brings the pack back', function (): void {
    // The panel's tests stop the event that tells of it.
    Event::swap(Event::getFacadeRoot()->dispatcher);
    $this->world->pack('mypack', 'pack-1', [], ['overrides/config/a.toml' => 'a']);
    ($this->install)('pack-1');
    $this->travel(1)->minutes();
    ($this->remove)()->assertAccepted();
    ($this->content)()->assertJsonPath('pack', null);

    $uuid = end($this->world->backups);
    app(RestoresBackupStatuses::class)->restoreStatus($uuid, $this->server->node, true);
    ($this->content)()->assertJsonPath('pack.version', 'pack-1');
});

test('nothing is removed without a pack, a stopped server, a backup or a look at the changes', function (): void {
    $this->postJson("{$this->url}/packs/removal/plan")->assertStatus(409);
    $this->postJson("{$this->url}/packs/removal", ['without_backup' => true, 'fingerprint' => 'x'])->assertStatus(409);

    $this->world->pack('mypack', 'pack-1', [['mods/lithium.jar', 'lithium one']]);
    ($this->install)('pack-1');
    $this->world->changes = [];
    $this->postJson("{$this->url}/packs/removal", ['without_backup' => false, 'fingerprint' => 'x'])->assertStatus(409);
    $this->server->forceFill(['backup_limit' => 1])->save();
    ($this->plan)()->assertJsonPath('backup', false);
    ($this->remove)()->assertStatus(422);
    $this->world->state = ['state' => 'running', 'utilization' => ['uptime' => 60_000]];
    ($this->plan)()->assertJsonPath('stopped', false);
    ($this->remove)()->assertStatus(409);
    expect($this->world->changes)->toBe([]);

    [$other, $server] = $this->generateTestAccount(['ext.quarry.view', 'ext.quarry.settings']);
    useEgg($server, 'Fabric');
    $this->actingAs($other);
    $this->postJson("/api/client/servers/{$server->uuid}/extensions/quarry/packs/removal/plan")->assertForbidden();
    $this->postJson("/api/client/servers/{$server->uuid}/extensions/quarry/packs/removal")->assertForbidden();
});
