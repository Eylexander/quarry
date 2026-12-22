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
    useEgg($this->server, 'Quilt');
    $this->url = "/api/client/servers/{$this->server->uuid}/extensions/quarry";
    $this->world->put('logs/latest.log', '[12:00:00] [main/INFO]: Loading Minecraft 1.20.1 with Quilt Loader 0.26.0');
    $this->actingAs($this->user);
    $this->updates = function (string ...$installed): array {
        foreach ($installed as $name) {
            $this->world->put("mods/{$name}.jar", "contents of {$name}");
        }
        $this->getJson("{$this->url}/content")->assertOk();

        return $this->getJson("{$this->url}/content/updates")->assertOk()->json();
    };
});

test('newer versions that run here are offered', function (): void {
    $this->world->release('a', 'a-1');
    $this->world->release('a', 'a-2', ['published' => '2026-02-01T00:00:00Z', 'number' => '2.0']);
    $this->world->release('a', 'a-3', ['published' => '2026-03-01T00:00:00Z', 'minecraft' => ['1.21']]);
    $this->world->release('b', 'b-1');
    $this->world->put('mods/own.jar', 'own');
    expect(($this->updates)('a-1', 'b-1'))->toBe([['path' => 'mods/a-1.jar', 'version_id' => 'a-2', 'version' => '2.0']]);
});

test('nothing older is offered', function (): void {
    $this->world->release('a', 'a-1', ['published' => '2025-01-01T00:00:00Z']);
    $this->world->release('a', 'a-2', ['published' => '2026-01-01T00:00:00Z', 'channel' => 'beta']);
    expect(($this->updates)('a-2'))->toBe([]);
});

test('betas are only offered to those who run one', function (): void {
    $this->world->release('a', 'a-1');
    $this->world->release('a', 'a-2', ['published' => '2026-02-01T00:00:00Z', 'channel' => 'beta']);
    $this->world->release('b', 'b-1', ['channel' => 'beta']);
    $this->world->release('b', 'b-2', ['published' => '2026-02-01T00:00:00Z', 'channel' => 'beta']);
    $this->world->release('c', 'c-1', ['channel' => 'beta']);
    $this->world->release('c', 'c-2', ['published' => '2026-02-01T00:00:00Z']);
    $this->world->release('c', 'c-3', ['published' => '2026-03-01T00:00:00Z', 'channel' => 'alpha']);
    expect(array_column(($this->updates)('a-1', 'b-1', 'c-1'), 'version_id'))->toBe(['b-2', 'c-2']);
});

test('the same version built for another loader is no update', function (): void {
    $this->world->release('a', 'a-quilt', ['loaders' => ['quilt'], 'published' => '2026-01-01T00:00:00Z']);
    $this->world->release('a', 'a-fabric', ['loaders' => ['fabric'], 'published' => '2026-01-01T00:10:00Z']);
    expect(($this->updates)('a-quilt'))->toBe([]);
});

test('an answer is remembered until the files change', function (): void {
    $this->world->release('a', 'a-1');
    $this->world->release('b', 'b-1');
    $asked = fn (): int => count(array_filter($this->world->modrinthRequests, fn ($request): bool => str_ends_with($request->url(), '/update')));
    ($this->updates)('a-1');
    $before = $asked();
    ($this->updates)('a-1');
    expect($before)->toBeGreaterThan(0)->and($asked())->toBe($before);
    ($this->updates)('a-1', 'b-1');
    expect($asked())->toBeGreaterThan($before);
});

test('updates can be seen by who may see the content', function (): void {
    [$user, $server] = $this->generateTestAccount(['ext.quarry.view']);
    [$other, $hidden] = $this->generateTestAccount(['websocket.connect']);
    useEgg($server, 'Fabric 1.20.1');
    useEgg($hidden, 'Fabric');
    $url = fn ($server): string => "/api/client/servers/{$server->uuid}/extensions/quarry/content/updates";
    $this->actingAs($user)->getJson($url($server))->assertOk();
    $this->actingAs($other)->getJson($url($hidden))->assertForbidden();
});
