<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Sleep;
use Pterodactyl\Contracts\Backups\RestoresBackupStatuses;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Tests\Integration\IntegrationTestCase;
use Quarry\Jobs\ApplyChange;
use Quarry\Models\ContentFile;
use Quarry\Models\ServerPack;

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

    foreach (['lithium' => 'client_and_server', 'sodium' => 'client_only', 'lib' => 'client_only', 'needslib' => 'client_and_server'] as $mod => $environment) {
        $this->world->release($mod, "{$mod}-1", ['contents' => "{$mod} one", 'environment' => $environment, 'requires' => $mod === 'needslib' ? ['lib'] : []]);
    }

    $this->plan = fn (string $version, ?array $choices = null, ?array $keep = null) => $this->postJson("{$this->url}/packs/plan", ['version' => $version, 'choices' => $choices, 'keep' => $keep])->assertOk();
    $this->apply = fn (string $version, ?array $choices = null, bool $withoutBackup = false, ?array $keep = null) => $this->postJson("{$this->url}/packs/apply", [
        'version' => $version, 'choices' => $choices, 'keep' => $keep, 'without_backup' => $withoutBackup, 'fingerprint' => ($this->plan)($version, $choices, $keep)->json('fingerprint'),
    ]);
    /** Installs the version, after which it is known what every mod is. */
    $this->install = function (string $version, ?array $choices = null, ?array $keep = null): void {
        ($this->apply)($version, $choices, keep: $keep)->assertAccepted();
        $this->getJson("{$this->url}/content")->assertOk()->assertJsonPath('change.status', 'done')->assertJsonPath('change.error', null);
        $this->getJson("{$this->url}/content")->assertJsonPath('scan.remaining', 0);
    };
    $this->change = fn () => $this->getJson("{$this->url}/content")->assertOk()->json('change');
});
afterEach(fn () => Carbon\Carbon::setTestNow());

test('a pack is installed with its own files, after a backup', function (): void {
    $this->world->pack('mypack', 'pack-1', [['mods/lithium.jar', 'lithium one'], ['datapacks/terrain.zip', 'terrain'], ['mods/client.jar', 'client', 'unsupported']], [
        'overrides/config/a.toml' => 'a', 'overrides/config/deep/b.toml' => 'b', 'overrides/mods/own.jar' => 'own', 'overrides/resourcepacks/x.zip' => 'x', 'client-overrides/no' => 'no',
    ]);

    ($this->plan)('pack-1')->assertJsonPath('added', ['Lithium', 'terrain.zip'])->assertJsonPath('config_files', 3)
        ->assertJsonPath('choices', [])->assertJsonPath('stopped', true)->assertJsonPath('backup', true)->assertJsonPath('old_loader', null);
    expect($this->world->changes)->toBe([]);

    ($this->install)('pack-1');
    expect($this->world->backups)->toHaveCount(1)
        ->and($this->world->in('mods', 'config', 'datapacks', 'resourcepacks', '.quarry-pack', '.quarry-old'))->toBe([
            'config/a.toml' => 'a', 'config/deep/b.toml' => 'b', 'datapacks/terrain.zip' => 'terrain', 'mods/lithium.jar' => 'lithium one', 'mods/own.jar' => 'own',
        ])
        ->and($this->world->locked)->toBe([]);
    $this->getJson("{$this->url}/content")->assertJsonPath('pack.version', 'pack-1')->assertJsonPath('pack.project.title', 'Mypack')->assertJsonPath('items.0.project.title', 'Lithium');
    // Its hash came with the pack, so only the pack's own jar had to be read.
    expect($this->world->reads)->not->toContain('mods/lithium.jar')->toContain('mods/own.jar');
});

test('mods that only work for players are left out, whatever the pack says, unless they are needed or wanted', function (): void {
    $this->world->pack('mypack', 'pack-1', [['mods/sodium.jar', 'sodium one', 'required'], ['mods/lib.jar', 'lib one', 'required'], ['mods/needslib.jar', 'needslib one'], ['mods/lithium.jar', 'lithium one', 'optional']]);

    $plan = ($this->plan)('pack-1');
    expect($plan->json('added'))->toEqualCanonicalizing(['Lib', 'Needslib'])
        ->and(array_map(fn (array $choice): array => [$choice['title'], $choice['reason'], $choice['chosen']], $plan->json('choices')))->toBe([['Sodium', 'client', false], ['Lithium', 'optional', false]]);

    ($this->install)('pack-1', ['mods/lithium.jar']);
    expect(array_keys($this->world->in('mods')))->toBe(['mods/lib.jar', 'mods/lithium.jar', 'mods/needslib.jar']);
    // The next version proposes the same again.
    expect(array_column(($this->plan)('pack-1')->json('choices'), 'chosen', 'title'))->toBe(['Sodium' => false, 'Lithium' => true]);
});

test('installed versions of the same mods are replaced, and the files of the server itself stay', function (): void {
    $this->world->release('lithium', 'lithium-0', ['contents' => 'lithium zero']);
    $this->world->put('mods/lithium-old.jar', 'lithium zero');
    $this->world->put('mods/mine.jar', 'mine');
    $this->world->put('config/a.toml', 'was here');
    $this->world->put('server.properties', 'motd=mine');
    $this->getJson("{$this->url}/content")->assertOk();
    $this->world->pack('mypack', 'pack-1', [['mods/lithium.jar', 'lithium one']], ['overrides/config/a.toml' => 'pack', 'overrides/server.properties' => 'motd=pack', 'overrides/eula.txt' => 'eula=true']);

    ($this->plan)('pack-1')->assertJsonPath('replaced', ['Lithium'])->assertJsonPath('added', [])->assertJsonPath('others', [['path' => 'mods/mine.jar', 'title' => 'mine.jar', 'kept' => false]])
        ->assertJsonPath('overwritten', ['config/a.toml'])->assertJsonPath('kept', ['server.properties']);
    ($this->install)('pack-1');
    expect($this->world->in('mods', 'config'))->toBe(['config/a.toml' => 'pack', 'mods/lithium.jar' => 'lithium one', 'mods/mine.jar.disabled' => 'mine'])
        ->and($this->world->files['server.properties'])->toBe('motd=mine')
        ->and($this->world->files)->not->toHaveKey('eula.txt');
});

test('mods that are not in a new pack are turned off, unless the user keeps them', function (): void {
    $this->world->release('mine', 'mine-1', ['contents' => 'mine', 'requires' => ['helper']]);
    $this->world->release('helper', 'helper-1', ['contents' => 'helper']);
    $this->world->pack('mypack', 'pack-1', [['mods/lithium.jar', 'lithium one']]);
    $this->world->pack('mypack', 'pack-2', [['mods/lithium.jar', 'lithium one'], ['mods/more.jar', 'more']]);
    $this->world->pack('other', 'other-1', [['mods/needslib.jar', 'needslib one'], ['mods/lib.jar', 'lib one']]);
    $this->world->put('mods/private.jar', 'private');
    $this->getJson("{$this->url}/content")->assertOk();
    $others = fn ($plan): array => array_column($plan->json('others'), 'kept', 'path');

    expect($others(($this->plan)('pack-1')))->toBe(['mods/private.jar' => false]);
    ($this->install)('pack-1');
    expect(array_keys($this->world->in('mods')))->toBe(['mods/lithium.jar', 'mods/private.jar.disabled']);

    // What was added to a pack stays when the pack is updated.
    foreach (['mine', 'helper', 'loose'] as $name) {
        $this->world->put("mods/{$name}.jar", $name);
    }
    $this->getJson("{$this->url}/content")->assertOk();
    expect($others(($this->plan)('pack-2')))->toEqualCanonicalizing(['mods/helper.jar' => true, 'mods/loose.jar' => true, 'mods/mine.jar' => true]);
    ($this->install)('pack-2');

    // What a mod that is kept needs is kept too.
    expect($others(($this->plan)('other-1')))->each->toBeFalse()
        ->and($others(($this->plan)('other-1', null, ['mods/mine.jar'])))->toEqualCanonicalizing(['mods/helper.jar' => true, 'mods/loose.jar' => false, 'mods/mine.jar' => true]);
    ($this->install)('other-1', null, ['mods/mine.jar']);
    expect(array_keys($this->world->in('mods')))->toBe(['mods/helper.jar', 'mods/lib.jar', 'mods/loose.jar.disabled', 'mods/mine.jar', 'mods/needslib.jar', 'mods/private.jar.disabled']);
});

test('mods that were turned off for a pack are turned on again when it fails', function (): void {
    $this->world->pack('mypack', 'pack-1', [['mods/lithium.jar', 'lithium one']]);
    $this->world->put('mods/private.jar', 'private');
    $this->getJson("{$this->url}/content")->assertOk();
    $this->world->afterChange = function (string $change): void {
        if (str_starts_with($change, 'rename mods/private.jar ')) {
            $this->world->failing['rename'] = 1;
        }
    };

    ($this->apply)('pack-1')->assertAccepted();
    expect(($this->change)()['status'])->toBe('failed')
        ->and($this->world->in('mods'))->toBe(['mods/private.jar' => 'private']);
    $this->world->afterChange = null;
    $this->postJson("{$this->url}/content/change/retry")->assertAccepted();
    expect(array_keys($this->world->in('mods')))->toBe(['mods/lithium.jar', 'mods/private.jar.disabled']);
});

test('an update removes what is gone, keeps what the user changed and what they turned off', function (): void {
    $this->world->release('lithium', 'lithium-2', ['contents' => 'lithium two']);
    $this->world->pack('mypack', 'pack-1', [['mods/lithium-1.jar', 'lithium one'], ['mods/needslib.jar', 'needslib one'], ['mods/lib.jar', 'lib one']],
        ['overrides/config/same.toml' => 'same', 'overrides/config/edited.toml' => 'v1', 'overrides/config/new.toml' => 'v1', 'overrides/config/gone.toml' => 'gone', 'overrides/config/gone-edited.toml' => 'gone']);
    $this->world->pack('mypack', 'pack-2', [['mods/lithium-2.jar', 'lithium two']], ['overrides/config/same.toml' => 'same', 'overrides/config/edited.toml' => 'v2', 'overrides/config/new.toml' => 'v2']);
    $this->world->pack('mypack', 'pack-3', [['mods/lithium-2.jar', 'lithium two']], ['overrides/config/edited.toml' => 'v3', 'overrides/config/new.toml' => 'v3']);
    ($this->install)('pack-1');

    $this->world->put('config/same.toml', 'mine');
    $this->world->put('config/edited.toml', 'my');
    $this->world->put('config/gone-edited.toml', 'mine');
    $this->world->put('mods/lithium-1.jar.disabled', $this->world->files['mods/lithium-1.jar'], $this->world->modified['mods/lithium-1.jar']);
    unset($this->world->files['mods/lithium-1.jar']);

    $plan = ($this->plan)('pack-2')->assertJsonPath('replaced', ['Lithium'])->assertJsonPath('overwritten', ['config/new.toml']);
    expect($plan->json('removed'))->toEqualCanonicalizing(['Needslib', 'Lib', 'config/gone.toml'])
        ->and($plan->json('kept'))->toEqualCanonicalizing(['config/edited.toml', 'config/gone-edited.toml']);
    ($this->install)('pack-2');
    $expected = ['config/edited.toml' => 'my', 'config/gone-edited.toml' => 'mine', 'config/new.toml' => 'v2', 'config/same.toml' => 'mine', 'mods/lithium-2.jar.disabled' => 'lithium two'];
    expect($this->world->in('mods', 'config'))->toBe($expected);

    // The user's changes are still theirs one version later.
    ($this->install)('pack-3');
    expect($this->world->in('mods', 'config'))->toBe([...$expected, 'config/new.toml' => 'v3']);
});

test('another pack brings its own settings, also where those of the old pack were changed', function (): void {
    $this->world->pack('mypack', 'pack-1', [], ['overrides/config/a.toml' => 'same', 'overrides/config/b.toml' => 'old', 'overrides/config/only-old.toml' => 'old', 'overrides/server.properties' => 'old', 'overrides/icon.png' => 'old']);
    $this->world->pack('other', 'other-1', [], ['overrides/config/a.toml' => 'same', 'overrides/config/b.toml' => 'new', 'overrides/server.properties' => 'new', 'overrides/icon.png' => 'new']);
    ($this->install)('pack-1');
    foreach (['config/a.toml', 'config/b.toml', 'config/only-old.toml', 'server.properties'] as $path) {
        $this->world->put($path, 'changed');
    }

    $plan = ($this->plan)('other-1');
    expect($plan->json('overwritten'))->toEqualCanonicalizing(['config/a.toml', 'config/b.toml', 'icon.png'])
        ->and($plan->json('kept'))->toEqualCanonicalizing(['config/only-old.toml', 'server.properties']);
    ($this->install)('other-1');
    expect($this->world->in('config'))->toBe(['config/a.toml' => 'same', 'config/b.toml' => 'new', 'config/only-old.toml' => 'changed'])
        ->and($this->world->files['server.properties'])->toBe('changed')->and($this->world->files['icon.png'])->toBe('new');
});

test('a world that exists is not mixed with that of the pack', function (): void {
    $this->world->pack('mypack', 'pack-1', [], ['overrides/world/level.dat' => 'theirs', 'overrides/world/region/r.0.0.mca' => 'theirs', 'overrides/config/a' => 'a']);
    $this->world->put('world/level.dat', 'mine');
    ($this->plan)('pack-1')->assertJsonPath('kept', ['world/']);
    ($this->install)('pack-1');
    expect($this->world->in('world', 'config'))->toBe(['config/a' => 'a', 'world/level.dat' => 'mine']);
});

test('when moving the files fails, everything is as it was, and it can be tried again', function (): void {
    $this->world->release('lithium', 'lithium-0', ['contents' => 'lithium zero']);
    $this->world->put('mods/lithium.jar', 'lithium zero');
    $this->world->put('config/a.toml', 'mine');
    $this->getJson("{$this->url}/content")->assertOk();
    $before = $this->world->in('mods', 'config');
    $this->world->pack('mypack', 'pack-1', [['mods/lithium.jar', 'lithium one'], ['mods/new.jar', 'new']], ['overrides/config/a.toml' => 'pack', 'overrides/config/b.toml' => 'pack']);

    // The old files are moved aside, then the node refuses once.
    $this->world->afterChange = function (string $change): void {
        if (str_starts_with($change, 'rename') && str_contains($change, ' .quarry-old/')) {
            $this->world->failing['rename'] = 1;
            $this->world->afterChange = null;
        }
    };
    ($this->apply)('pack-1')->assertAccepted();
    $change = ($this->change)();
    expect($change['status'])->toBe('failed')->and($change['error'])->toContain('The old files were put back.')
        ->and($this->world->in('mods', 'config', '.quarry-old'))->toBe($before)
        ->and(ServerPack::query()->find($this->server->uuid)->project_id)->toBeNull();

    $this->postJson("{$this->url}/content/change/retry")->assertAccepted();
    expect(($this->change)()['status'])->toBe('done')
        ->and($this->world->in('mods', 'config', '.quarry-old', '.quarry-pack'))->toBe(['config/a.toml' => 'pack', 'config/b.toml' => 'pack', 'mods/lithium.jar' => 'lithium one', 'mods/new.jar' => 'new'])
        // The backup from the first try is still good.
        ->and($this->world->backups)->toHaveCount(1);
});

test('an installation goes on after any interruption', function (): void {
    $this->world->release('lithium', 'lithium-0', ['contents' => 'lithium zero']);
    $this->world->pack('mypack', 'pack-1', [['mods/lithium.jar', 'lithium one'], ['mods/new.jar', 'new']], ['overrides/config/a.toml' => 'pack', 'overrides/config/b.toml' => 'pack']);
    $done = ['config/a.toml' => 'pack', 'config/b.toml' => 'pack', 'mods/lithium.jar' => 'lithium one', 'mods/new.jar' => 'new'];
    $this->server->forceFill(['backup_limit' => 100])->save();
    $files = $this->world->files;
    for ($lost = 1; $lost < 20; $lost++) {
        ServerPack::query()->delete();
        $this->world->files = $files;
        $this->world->changes = [];
        $this->world->put('mods/lithium.jar', 'lithium zero');
        $this->world->put('config/a.toml', 'mine');
        $this->getJson("{$this->url}/content")->assertOk();
        $this->world->loseAnswerTo = $lost;
        ($this->apply)('pack-1')->assertAccepted();
        if (! $this->world->wingsDown) {
            break;
        }

        $this->world->wingsDown = false;
        ApplyChange::dispatch($this->server->uuid);
        expect(($this->change)()['error'])->toBeNull("after change {$lost}")
            ->and($this->world->in('mods', 'config', '.quarry-old', '.quarry-pack'))->toBe($done, "after change {$lost}")
            ->and($this->world->locked)->toBe([], "after change {$lost}");
    }

    expect($lost)->toBeGreaterThan(6);
});

test('files are recorded outside a transaction, in which a row that a page just added cannot be seen', function (): void {
    $this->world->pack('mypack', 'pack-1', [['mods/lithium.jar', 'lithium one']]);
    $levels = [];
    ContentFile::saving(function (ContentFile $file) use (&$levels): void {
        $levels[] = Illuminate\Support\Facades\DB::transactionLevel();
    });
    $outside = Illuminate\Support\Facades\DB::transactionLevel();

    ($this->install)('pack-1');
    // Creating a row that may exist takes a savepoint of its own.
    expect($levels)->not->toBeEmpty()->and(max($levels))->toBe($outside + 1);
});

test('a node that is busy or may not download is worked around', function (Closure $trouble): void {
    $trouble($this->world);
    $this->world->pack('mypack', 'pack-1', [['mods/a.jar', 'aa'], ['mods/b.jar', 'bb'], ['mods/c.jar', 'cc'], ['mods/d.jar', 'dd'], ['mods/e.jar', 'ee']], ['overrides/config/a' => 'a']);
    ($this->install)('pack-1');
    expect($this->world->in('mods', 'config'))->toBe(['config/a' => 'a', 'mods/a.jar' => 'aa', 'mods/b.jar' => 'bb', 'mods/c.jar' => 'cc', 'mods/d.jar' => 'dd', 'mods/e.jar' => 'ee']);
})->with([
    'busy' => [fn () => fn (FakeWorld $world) => $world->pullsRefused = 2],
    'not allowed' => [fn () => fn (FakeWorld $world) => $world->pullDisabled = true],
    'downloads break off' => [fn () => fn (FakeWorld $world) => $world->pulledBytes = 1],
]);

test('a download that is not what the pack asked for changes nothing', function (): void {
    $this->world->pack('mypack', 'pack-1', [['mods/a.jar', 'good']]);
    $this->world->downloads['https://cdn.modrinth.com/data/x/a.jar'] = 'evil';
    $this->world->pullDisabled = true;
    ($this->apply)('pack-1')->assertAccepted();
    expect(($this->change)()['error'])->toContain('is not the file that was published')->toContain('Nothing on the server was changed.');
    // The wrong file has the right size, but is not used by the next try either.
    $this->postJson("{$this->url}/content/change/retry")->assertAccepted();
    expect(($this->change)()['status'])->toBe('failed')->and($this->world->in('mods', '.quarry-pack'))->toBe([]);
});

test('without room for a backup the user has to agree, and none is made or removed', function (): void {
    $this->server->forceFill(['backup_limit' => 0])->save();
    $this->world->pack('mypack', 'pack-1', [['mods/a.jar', 'a']]);
    ($this->plan)('pack-1')->assertJsonPath('backup', false);
    ($this->apply)('pack-1')->assertStatus(422);
    expect($this->world->changes)->toBe([]);
    ($this->apply)('pack-1', null, true)->assertAccepted();
    expect(($this->change)()['status'])->toBe('done')->and($this->world->backups)->toBe([]);
});

test('a backup that fails stops everything, and trying again makes another', function (): void {
    $this->world->backupsWork = false;
    $this->world->pack('mypack', 'pack-1', [['mods/a.jar', 'a']]);
    ($this->apply)('pack-1')->assertAccepted();
    expect(($this->change)()['error'])->toContain('The backup failed. Nothing on the server was changed.')->and($this->world->changes)->toBe([]);
    $this->world->backupsWork = true;
    $this->postJson("{$this->url}/content/change/retry")->assertAccepted();
    expect(($this->change)()['status'])->toBe('done')->and($this->world->backups)->toHaveCount(2);
});

test('a plan that has to wait for the scan starts it', function (): void {
    $this->world->pack('mypack', 'pack-1', [['mods/lithium.jar', 'lithium one']]);
    $this->world->put('mods/new.jar', 'new');

    $this->postJson("{$this->url}/packs/plan", ['version' => 'pack-1'])->assertConflict();
    ($this->plan)('pack-1')->assertJsonPath('added', ['Lithium']);
});

test('a running server is left alone', function (): void {
    $this->world->pack('mypack', 'pack-1', [['mods/a.jar', 'a']]);
    $this->world->state = ['state' => 'running', 'utilization' => ['uptime' => 60_000]];
    ($this->plan)('pack-1')->assertJsonPath('stopped', false);
    ($this->apply)('pack-1')->assertStatus(409);
    expect($this->world->changes)->toBe([]);
});

test('what changed since the user looked is not installed unseen', function (): void {
    $this->world->pack('mypack', 'pack-1', [['mods/lithium.jar', 'lithium one']]);
    $fingerprint = ($this->plan)('pack-1')->json('fingerprint');
    $this->world->put('mods/lithium.jar', 'something else');
    $this->getJson("{$this->url}/content")->assertOk();
    $this->postJson("{$this->url}/packs/apply", ['version' => 'pack-1', 'without_backup' => false, 'fingerprint' => $fingerprint])->assertStatus(409);
});

test('a pack for another version says what to set', function (): void {
    foreach ([['MC_VERSION', 'Minecraft Version'], ['LOADER_VERSION', 'Loader Version'], ['FABRIC_VERSION', 'Installer']] as [$variable, $name]) {
        EggVariable::query()->forceCreate(['egg_id' => $this->server->egg_id, 'name' => $name, 'description' => '', 'env_variable' => $variable, 'default_value' => 'latest', 'user_viewable' => true, 'user_editable' => true, 'rules' => 'string']);
    }

    $this->world->pack('mypack', 'pack-1', [], [], ['needs' => ['minecraft' => '1.21.1', 'fabric-loader' => '0.19.5'], 'minecraft' => ['1.21.1']]);
    ($this->plan)('pack-1')->assertJsonPath('mismatch.minecraft', '1.21.1')->assertJsonPath('mismatch.variables', [
        ['name' => 'Minecraft Version', 'value' => '1.21.1'], ['name' => 'Loader Version', 'value' => '0.19.5'],
    ]);
    $this->postJson("{$this->url}/packs/apply", ['version' => 'pack-1', 'without_backup' => true, 'fingerprint' => 'x'])->assertStatus(422);
});

test('an older loader is a warning', function (): void {
    $this->world->pack('mypack', 'pack-1', [], [], ['needs' => ['minecraft' => '1.20.1', 'fabric-loader' => '0.19.5']]);
    ($this->plan)('pack-1')->assertJsonPath('old_loader', ['installed' => '0.18.6', 'wanted' => '0.19.5']);
});

test('restoring a backup also brings back which pack is installed', function (): void {
    // The panel's tests stop the event that tells of it.
    Event::swap(Event::getFacadeRoot()->dispatcher);
    foreach (['pack-1', 'pack-2'] as $version) {
        $this->world->pack('mypack', $version, [], ['overrides/config/a.toml' => $version]);
    }
    $restore = function (string $uuid): void {
        $backup = Backup::query()->where('uuid', $uuid)->firstOrFail();
        app(RestoresBackupStatuses::class)->restoreStatus($uuid, $backup->server->node, true);
    };
    $installed = fn (): ?string => $this->getJson("{$this->url}/content")->assertOk()->json('pack.version');
    ($this->install)('pack-1');
    $this->travel(1)->minutes();
    ($this->install)('pack-2');
    $this->travel(1)->minutes();
    [$beforeFirst, $beforeSecond] = $this->world->backups;

    // One made since has the pack in it.
    $later = Backup::factory()->create(['server_id' => $this->server->id, 'is_successful' => true, 'completed_at' => now(), 'created_at' => now()]);
    $restore($later->uuid);
    expect($installed())->toBe('pack-2');

    $restore($beforeSecond);
    $this->world->put('config/a.toml', 'pack-1');
    expect($installed())->toBe('pack-1');
    // Quarry knows what that version brought, so its file is not taken for one of the user.
    ($this->plan)('pack-2')->assertJsonPath('overwritten', ['config/a.toml'])->assertJsonPath('kept', []);

    ($this->install)('pack-2');
    $restore($beforeFirst);
    expect($installed())->toBeNull();
});

test('after a reinstall the old log no longer says which version runs', function (): void {
    $this->getJson("{$this->url}/platform")->assertJsonPath('minecraft', '1.20.1');
    EggVariable::query()->forceCreate(['egg_id' => $this->server->egg_id, 'name' => 'Version', 'description' => '', 'env_variable' => 'MC_VERSION', 'default_value' => '1.21.1', 'user_viewable' => true, 'user_editable' => true, 'rules' => 'string']);
    $this->server->forceFill(['installed_at' => '2026-12-05T00:00:00Z'])->save();
    event(new Pterodactyl\Events\Server\OperationCompleted($this->server->uuid, 'reinstall', true, $this->server->uuid));
    Cache::flush();
    $this->getJson("{$this->url}/platform")->assertJsonPath('minecraft', '1.21.1');

    $this->world->put('logs/latest.log', FABRIC_LOG, '2026-12-06T00:00:00Z');
    Cache::flush();
    $this->getJson("{$this->url}/platform")->assertJsonPath('minecraft', '1.20.1');
});

test('packs are searched for this version, or for any', function (): void {
    $this->world->search = ['total_hits' => 1, 'hits' => [['project_id' => 'mypack', 'title' => 'My pack', 'description' => 'd', 'author' => 'a', 'downloads' => 5]]];
    $facets = fn (): array => json_decode(end($this->world->modrinthRequests)['facets'], true);
    $this->getJson("{$this->url}/packs?query=my")->assertOk()->assertJsonPath('items.0.id', 'mypack');
    expect($facets())->toContain(['project_type:modpack'], ['versions:1.20.1'], ['environment!=client_only']);
    $this->getJson("{$this->url}/packs?all=1")->assertOk();
    expect($facets())->not->toContain(['versions:1.20.1']);

    $this->world->pack('mypack', 'pack-1', [], [], ['published' => '2026-01-01T00:00:00Z']);
    $this->world->pack('mypack', 'pack-2', [], [], ['published' => '2026-02-01T00:00:00Z', 'minecraft' => ['1.21.1']]);
    $this->world->pack('mypack', 'pack-3', [], [], ['environment' => 'client_only']);
    expect(array_column($this->getJson("{$this->url}/packs/mypack/versions")->assertOk()->json(), 'fits', 'id'))->toBe(['pack-2' => false, 'pack-1' => true]);
});

test('modpacks need the permission for content, and a server with mods', function (): void {
    [$other, $server] = $this->generateTestAccount(['ext.quarry.view', 'ext.quarry.settings']);
    useEgg($server, 'Fabric');
    $url = "/api/client/servers/{$server->uuid}/extensions/quarry";
    $this->actingAs($other);
    $this->getJson("{$url}/packs")->assertForbidden();
    $this->getJson("{$url}/packs/x/versions")->assertForbidden();
    $this->postJson("{$url}/packs/plan")->assertForbidden();
    $this->postJson("{$url}/packs/apply")->assertForbidden();
    $this->postJson("{$url}/content/change/retry")->assertForbidden();
    $this->getJson("{$this->url}/packs")->assertNotFound();

    $this->actingAs($this->user);
    useEgg($this->server, 'Paper');
    $this->world->put('logs/latest.log', PAPER_LOG);
    Cache::flush();
    $this->getJson("{$this->url}/packs")->assertStatus(409);
});
