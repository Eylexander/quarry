<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Tests\Integration\IntegrationTestCase;
use Quarry\Jobs\ApplyChange;

require_once __DIR__.'/helpers.php';

uses(IntegrationTestCase::class, DatabaseTransactions::class);

beforeEach(function (): void {
    loadQuarry();
    Sleep::fake(syncWithCarbon: true);
    $this->world = FakeWorld::start();
    [$this->user, $this->server] = $this->generateTestAccount();
    useEgg($this->server, 'Fabric');
    $this->url = "/api/client/servers/{$this->server->uuid}/extensions/quarry";
    $this->world->put('logs/latest.log', FABRIC_LOG);
    $this->actingAs($this->user);

    $this->world->release('mod', 'mod-1', ['contents' => 'old mod', 'number' => '1.0']);
    $this->world->release('mod', 'mod-2', ['contents' => 'new mod!', 'number' => '2.0', 'published' => '2026-02-01T00:00:00Z']);
    $this->content = fn () => $this->getJson("{$this->url}/content")->assertOk();
    $this->apply = fn (array $versions, array $enable = []) => $this->postJson("{$this->url}/content/apply", ['versions' => $versions, 'enable' => $enable]);
    $this->jars = function (): array {
        $files = array_filter($this->world->files, fn (string $path): bool => str_starts_with($path, 'mods/'), ARRAY_FILTER_USE_KEY);
        ksort($files);

        return $files;
    };
});
afterEach(fn () => Carbon\Carbon::setTestNow());

test('mods are installed and known without reading them again', function (): void {
    $this->world->release('api', 'api-1', ['contents' => 'api']);
    ($this->apply)(['api-1', 'mod-2'])->assertAccepted();

    expect(($this->jars)())->toBe(['mods/api-1.jar' => 'api', 'mods/mod-2.jar' => 'new mod!'])
        ->and($this->world->reads)->not->toContain('mods/mod-2.jar');
    ($this->content)()
        ->assertJsonPath('change.status', 'done')->assertJsonPath('change.done', 2)->assertJsonPath('change.total', 2)
        ->assertJsonPath('items.1.project.title', 'Mod')->assertJsonPath('items.1.version', '2.0')
        ->assertJsonPath('scan.remaining', 0);
});

test('an update leaves one file, and the old one stays until the new one is complete', function (): void {
    $this->world->put('mods/mod-1.jar', 'old mod');
    ($this->content)();
    $seen = [];
    $this->world->afterChange = function (string $change) use (&$seen): void {
        $seen[] = [$change, array_keys(($this->jars)())];
    };
    ($this->apply)(['mod-2'])->assertAccepted();

    expect(($this->jars)())->toBe(['mods/mod-2.jar' => 'new mod!'])
        ->and($seen[0][0])->toStartWith('pull mods/.quarry-')
        ->and($seen[0][1])->toContain('mods/mod-1.jar')->not->toContain('mods/mod-2.jar');
    // At no point could the server load both versions.
    foreach ($seen as [, $files]) {
        expect(count(array_filter($files, fn (string $file): bool => str_ends_with($file, '.jar'))))->toBeLessThanOrEqual(1);
    }
    ($this->content)()->assertJsonCount(1, 'items')->assertJsonPath('items.0.version', '2.0');
});

test('an update whose file has the same name works', function (): void {
    $this->world->release('same', 'same-1', ['contents' => 'aaaa', 'file' => 'same.jar']);
    $this->world->release('same', 'same-2', ['contents' => 'bbbb', 'file' => 'same.jar', 'published' => '2026-02-01T00:00:00Z']);
    $this->world->put('mods/same.jar', 'aaaa');
    ($this->content)();
    ($this->apply)(['same-2'])->assertAccepted();
    expect(($this->jars)())->toBe(['mods/same.jar' => 'bbbb']);
});

test('every installed copy is replaced, and a mod that is off stays off', function (): void {
    $this->world->put('mods/copy.jar.disabled', 'old mod');
    $this->world->put('mods/mod-1.jar.disabled', 'old mod');
    ($this->content)();
    ($this->apply)(['mod-2'])->assertAccepted();
    expect(($this->jars)())->toBe(['mods/mod-2.jar.disabled' => 'new mod!']);
});

test('a file that never arrives completely changes nothing', function (): void {
    $this->world->put('mods/mod-1.jar', 'old mod');
    ($this->content)();
    $this->world->pulledBytes = 3;
    ($this->apply)(['mod-2'])->assertAccepted();

    expect(($this->jars)())->toBe(['mods/mod-1.jar' => 'old mod']);
    $response = ($this->content)()->assertJsonPath('change.status', 'failed')->assertJsonPath('change.done', 0);
    expect($response->json('change.error'))->toContain('mod-2.jar');
});

test('the old file comes back when the new one cannot take its place', function (): void {
    $this->world->put('mods/mod-1.jar', 'old mod');
    ($this->content)();
    $renames = 0;
    $this->world->afterChange = function (string $change) use (&$renames): void {
        if (str_starts_with($change, 'rename') && ++$renames === 1) {
            $this->world->failing['rename'] = 1;
        }
    };
    ($this->apply)(['mod-2'])->assertAccepted();

    expect(($this->jars)())->toBe(['mods/mod-1.jar' => 'old mod']);
    ($this->content)()->assertJsonPath('change.status', 'failed')->assertJsonPath('items.0.version', '1.0');
});

test('the user is told where the old file is when it cannot be put back', function (): void {
    $this->world->put('mods/mod-1.jar', 'old mod');
    ($this->content)();
    $renames = 0;
    $this->world->afterChange = function (string $change) use (&$renames): void {
        if (str_starts_with($change, 'rename') && ++$renames === 1) {
            $this->world->failing['rename'] = 2;
        }
    };
    ($this->apply)(['mod-2'])->assertAccepted();

    expect(($this->jars)())->toBe(['mods/mod-1.jar.quarry-old' => 'old mod'])
        ->and(($this->content)()->json('change.error'))->toContain('mods/mod-1.jar.quarry-old');
});

test('a failure stops what comes after it', function (): void {
    $this->world->release('api', 'api-1');
    $this->world->downloads = array_filter($this->world->downloads, fn (string $url): bool => ! str_contains($url, 'mod-2'), ARRAY_FILTER_USE_KEY);
    ($this->apply)(['mod-2', 'api-1'])->assertAccepted();
    expect(($this->jars)())->toBe([]);
    ($this->content)()->assertJsonPath('change.status', 'failed')->assertJsonPath('change.done', 0)->assertJsonPath('change.total', 2);
});

test('a file Quarry does not know is never overwritten', function (string $existing): void {
    $this->world->put($existing, 'my own build');
    ($this->content)();
    ($this->apply)(['mod-2'])->assertAccepted();
    expect(($this->jars)())->toBe([$existing => 'my own build']);
    expect(($this->content)()->json('change.error'))->toContain('already');
})->with(['mods/mod-2.jar', 'mods/mod-2.jar.disabled']);

test('without downloads on the node, the panel passes the file on', function (): void {
    $this->world->pullDisabled = true;
    ($this->apply)(['mod-2'])->assertAccepted();
    expect(($this->jars)())->toBe(['mods/mod-2.jar' => 'new mod!'])
        ->and($this->world->changes[0])->toStartWith('write mods/.quarry-');
});

test('a file passed on by the panel must have the published contents', function (): void {
    $this->world->pullDisabled = true;
    foreach ($this->world->downloads as $url => $contents) {
        $this->world->downloads[$url] = strrev($contents);
    }
    ($this->apply)(['mod-2'])->assertAccepted();
    expect(($this->jars)())->toBe([]);
    ($this->content)()->assertJsonPath('change.status', 'failed');
});

test('a change survives the node going away at any point', function (int $after): void {
    $this->world->put('mods/mod-1.jar', 'old mod');
    ($this->content)();
    $changes = 0;
    $this->world->afterChange = function () use (&$changes, $after): void {
        $this->world->wingsDown = ++$changes === $after;
    };
    ($this->apply)(['mod-2'])->assertAccepted();
    expect(DB::table('quarry_changes')->value('status'))->toBe('running');

    $this->world->wingsDown = false;
    $this->travel(31)->seconds();
    ($this->content)();
    expect(($this->jars)())->toBe(['mods/mod-2.jar' => 'new mod!']);
    ($this->content)()->assertJsonPath('change.status', 'done')->assertJsonCount(1, 'items');
})->with(['after the download' => 1, 'after moving the old file' => 2, 'after moving the new file' => 3, 'after deleting the old file' => 4]);

test('a change survives losing the answer to something that was done', function (int $change, string $next): void {
    $this->world->put('mods/mod-1.jar', 'old mod');
    ($this->content)();
    $this->world->loseAnswerTo = $change;
    ($this->apply)([$next])->assertAccepted();
    expect(DB::table('quarry_changes')->value('status'))->toBe('running');

    $this->world->wingsDown = false;
    $this->travel(31)->seconds();
    ($this->content)();
    expect(array_values(($this->jars)()))->toBe(['new mod!']);
    ($this->content)()->assertJsonPath('change.status', 'done')->assertJsonCount(1, 'items')->assertJsonPath('items.0.version', '2.0');
})->with([1, 2, 3, 4])->with(['mod-2']);

test('a second change is refused while one is running', function (): void {
    Queue::fake();
    ($this->apply)(['mod-2'])->assertAccepted();
    ($this->content)()->assertJsonPath('change.status', 'running')->assertJsonPath('change.current', 'Mod');
    ($this->apply)(['mod-1'])->assertStatus(409);
    Queue::assertPushed(ApplyChange::class, 1);
});

test('what is asked for is checked again when it is applied', function (): void {
    $this->world->release('other', 'other-1', ['minecraft' => ['1.12']]);
    ($this->apply)(['other-1'])->assertUnprocessable();
    ($this->apply)(['mod-1', 'mod-2'])->assertUnprocessable();
    ($this->apply)([])->assertUnprocessable();
    ($this->apply)([], ['mods/../server.properties'])->assertUnprocessable();
    expect($this->world->changes)->toBe([]);
});

test('the user who asked is named in the activity log', function (): void {
    ActivityLog::query()->delete();
    ($this->apply)(['mod-2'])->assertAccepted();
    expect(ActivityLog::query()->whereNull('actor_id')->count())->toBe(0)
        ->and(ActivityLog::query()->where('event', 'server:file.pull')->sole()->actor_id)->toBe($this->user->id);
});

test('a finished change can be dismissed but a running one cannot', function (): void {
    ($this->apply)(['mod-2']);
    $this->deleteJson("{$this->url}/content/change")->assertNoContent();
    ($this->content)()->assertJsonPath('change', null);

    Queue::fake();
    ($this->apply)(['mod-1'])->assertAccepted();
    $this->deleteJson("{$this->url}/content/change")->assertStatus(409);
});

test('mods are turned off and on', function (): void {
    $this->world->put('mods/mod-1.jar', 'old mod');
    ($this->content)();
    $toggle = fn (string $path, bool $enabled) => $this->postJson("{$this->url}/content/toggle", ['path' => $path, 'enabled' => $enabled]);

    $toggle('mods/mod-1.jar', false)->assertNoContent();
    expect(($this->jars)())->toBe(['mods/mod-1.jar.disabled' => 'old mod']);
    $toggle('mods/mod-1.jar.disabled', false)->assertNoContent();
    $toggle('mods/mod-1.jar.disabled', true)->assertNoContent();
    expect(($this->jars)())->toBe(['mods/mod-1.jar' => 'old mod']);

    $toggle('mods/nothing.jar', false)->assertNotFound();
    $toggle('../server.jar', false)->assertNotFound();

    $this->world->put('mods/mod-1.jar.disabled', 'another copy');
    $toggle('mods/mod-1.jar', false)->assertStatus(409);
    expect(($this->jars)())->toHaveCount(2);
});

test('turning on as part of a change', function (): void {
    $this->world->put('mods/mod-1.jar.disabled', 'old mod');
    $this->world->release('needs', 'needs-1', ['requires' => ['mod']]);
    ($this->content)();
    ($this->apply)(['needs-1'], ['mods/mod-1.jar.disabled'])->assertAccepted();
    expect(array_keys(($this->jars)()))->toBe(['mods/mod-1.jar', 'mods/needs-1.jar']);
});

test('mods are removed', function (): void {
    $this->world->put('mods/mod-1.jar', 'old mod');
    $this->world->put('mods/keep.jar', 'keep');
    ($this->content)();
    $remove = fn (string $path) => $this->postJson("{$this->url}/content/remove", ['path' => $path]);

    $remove('mods/other.jar')->assertNotFound();
    $remove('logs/latest.log')->assertNotFound();
    $remove('mods/mod-1.jar')->assertNoContent();
    expect(array_keys(($this->jars)()))->toBe(['mods/keep.jar']);
});

test('nothing is turned off or removed while a change is running', function (): void {
    $this->world->put('mods/mod-1.jar', 'old mod');
    ($this->content)();
    Queue::fake();
    ($this->apply)(['mod-2'])->assertAccepted();
    $this->postJson("{$this->url}/content/toggle", ['path' => 'mods/mod-1.jar', 'enabled' => false])->assertStatus(409);
    $this->postJson("{$this->url}/content/remove", ['path' => 'mods/mod-1.jar'])->assertStatus(409);
    expect(array_keys(($this->jars)()))->toBe(['mods/mod-1.jar']);
});

test('what an installed mod is needed by is listed', function (): void {
    $this->world->release('api', 'api-1', ['contents' => 'api']);
    $this->world->release('user', 'user-1', ['contents' => 'user', 'requires' => ['api']]);
    $this->world->release('off', 'off-1', ['contents' => 'off', 'requires' => ['api']]);
    $this->world->put('mods/api.jar', 'api');
    $this->world->put('mods/user.jar', 'user');
    $this->world->put('mods/off.jar.disabled', 'off');
    ($this->content)();
    ($this->content)()->assertJsonPath('items.0.needed_by', ['User'])->assertJsonPath('items.2.needed_by', []);
});

test('a restart is asked for until the server has restarted', function (): void {
    $this->world->state = ['state' => 'running', 'utilization' => ['uptime' => 3_600_000]];
    ($this->content)()->assertJsonPath('restart', false);
    ($this->apply)(['mod-2'])->assertAccepted();
    ($this->content)()->assertJsonPath('restart', true);

    $this->travel(5)->minutes();
    $this->world->state = ['state' => 'running', 'utilization' => ['uptime' => 60_000]];
    Cache::flush();
    ($this->content)()->assertJsonPath('restart', false);
});

test('a stopped server needs no restart', function (): void {
    ($this->apply)(['mod-2'])->assertAccepted();
    ($this->content)()->assertJsonPath('restart', false);
});

test('changing content needs its permission', function (): void {
    [$user, $server] = $this->generateTestAccount(['ext.quarry.view']);
    useEgg($server, 'Fabric');
    $url = "/api/client/servers/{$server->uuid}/extensions/quarry/content";
    $this->actingAs($user);
    foreach (['apply', 'toggle', 'remove', 'uploaded'] as $action) {
        $this->postJson("{$url}/{$action}")->assertForbidden();
    }
    $this->deleteJson("{$url}/change")->assertForbidden();
});
