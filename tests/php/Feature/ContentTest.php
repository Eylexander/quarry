<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Events\Server\OperationCompleted;
use Pterodactyl\Models\User;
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
});

test('jars are listed with what Modrinth knows about them', function (): void {
    $this->world->put('mods/lithium.jar', 'lithium');
    $this->world->put('mods/private.jar.disabled', 'private');
    $this->world->put('mods/readme.txt', 'not a mod');
    $this->world->publish('lithium', 'gvQqBUqZ', 'Lithium', '0.11.2');

    // Tests run jobs at once, so the first request already scans; the next one shows the result.
    $this->actingAs($this->user)->getJson("{$this->url}/content")->assertOk();
    $response = $this->getJson("{$this->url}/content")->assertOk();

    $response->assertJsonPath('platform.software', 'fabric')
        ->assertJsonPath('platform.minecraft', '1.20.1')
        ->assertJsonPath('scan.remaining', 0)
        ->assertJsonCount(2, 'items')
        ->assertJsonPath('items.0.project.title', 'Lithium')
        ->assertJsonPath('items.0.version', '0.11.2')
        ->assertJsonPath('items.0.enabled', true)
        ->assertJsonPath('items.0.project.url', 'https://modrinth.com/project/gvQqBUqZ')
        ->assertJsonPath('items.1.name', 'private.jar')
        ->assertJsonPath('items.1.project', null)
        ->assertJsonPath('items.1.status', 'unknown')
        ->assertJsonPath('items.1.enabled', false);
});

test('a jar is read once and again only after it changes', function (): void {
    $this->world->put('mods/a.jar', 'one');
    $this->actingAs($this->user);
    $reads = fn (): int => count(array_keys($this->world->reads, 'mods/a.jar'));

    $this->getJson("{$this->url}/content");
    $this->getJson("{$this->url}/content");
    expect($reads())->toBe(1);

    $this->world->put('mods/a.jar', 'two', '2026-12-02T10:00:00Z');
    $this->getJson("{$this->url}/content");
    $this->getJson("{$this->url}/content");
    expect($reads())->toBe(2);
});

test('a jar renamed to disable it is not read again', function (): void {
    $this->world->put('mods/a.jar', 'one');
    $this->actingAs($this->user)->getJson("{$this->url}/content");

    unset($this->world->files['mods/a.jar']);
    $this->world->put('mods/a.jar.disabled', 'one');

    $this->getJson("{$this->url}/content")->assertJsonPath('items.0.enabled', false)->assertJsonPath('scan.remaining', 0);
    expect($this->world->reads)->not->toContain('mods/a.jar.disabled');
});

test('names that differ only in case are different files', function (): void {
    $this->world->put('mods/Map.jar', 'one');
    $this->world->put('mods/map.jar', 'two');

    $this->actingAs($this->user)->getJson("{$this->url}/content")->assertOk()->assertJsonCount(2, 'items');
});

test('removed jars disappear and an empty or missing folder is an empty list', function (): void {
    $this->world->put('mods/a.jar', 'one');
    $this->actingAs($this->user)->getJson("{$this->url}/content")->assertJsonCount(1, 'items');

    unset($this->world->files['mods/a.jar']);
    $this->getJson("{$this->url}/content")->assertOk()->assertJsonCount(0, 'items');
    expect(DB::table('quarry_files')->where('server_uuid', $this->server->uuid)->count())->toBe(0);
});

test('a node that cannot list the folder is an error, not an empty list', function (): void {
    $this->world->put('mods/a.jar', 'one');
    $this->actingAs($this->user)->getJson("{$this->url}/content")->assertOk();

    $this->world->listingBroken = 'mods';
    $this->getJson("{$this->url}/content")->assertStatus(500);
    expect(DB::table('quarry_files')->where('server_uuid', $this->server->uuid)->count())->toBe(1);
});

test('Modrinth being down still lists the files and is reported', function (): void {
    $this->world->put('mods/a.jar', 'one');
    $this->world->modrinthDown = true;
    $this->actingAs($this->user)->getJson("{$this->url}/content")->assertOk();

    $this->getJson("{$this->url}/content")->assertOk()
        ->assertJsonCount(1, 'items')
        ->assertJsonPath('scan.error', 'source')
        ->assertJsonPath('scan.remaining', 1);

    $this->world->modrinthDown = false;
    $this->postJson("{$this->url}/content/scan")->assertNoContent();
    $this->getJson("{$this->url}/content")->assertJsonPath('scan.error', null)->assertJsonPath('scan.remaining', 0);
});

test('Modrinth is told who is asking but nothing about the panel or its users', function (): void {
    $this->world->put('mods/a.jar', 'one');
    $this->actingAs($this->user)->getJson("{$this->url}/content");

    $request = $this->world->modrinthRequests[0];
    $version = json_decode((string) file_get_contents(getenv('QUARRY_DIR').'/quarry/extension.json'))->version;
    expect($request->header('User-Agent'))->toBe(["quarry-pterodactyl/{$version} (+https://github.com/Eylexander/quarry)"])
        ->and($request->hasHeader('Authorization'))->toBeFalse()
        ->and($request->body())->not->toContain($this->server->uuid);
});

test('content needs its permission and access to the server', function (): void {
    $this->world->put('mods/a.jar', 'one');
    [$allowed, $server] = $this->generateTestAccount(['ext.quarry.view']);
    [$refused, $other] = $this->generateTestAccount(['websocket.connect']);
    useEgg($server, 'Fabric');
    useEgg($other, 'Fabric');
    $path = fn ($target, string $end): string => "/api/client/servers/{$target->uuid}/extensions/quarry/{$end}";

    $this->actingAs($allowed)->getJson($path($server, 'content'))->assertOk();
    $this->putJson($path($server, 'platform'), ['minecraft' => '1.20.1'])->assertForbidden();

    $this->actingAs($refused);
    foreach (['platform', 'content'] as $end) {
        $this->getJson($path($other, $end))->assertForbidden();
    }
    $this->postJson($path($other, 'content/scan'))->assertForbidden();

    $this->actingAs(User::factory()->create())->getJson($path($server, 'content'))->assertNotFound();
});

test('deleting a server deletes what is stored about it', function (): void {
    $this->world->put('mods/a.jar', 'one');
    $this->actingAs($this->user)->getJson("{$this->url}/content");
    expect(DB::table('quarry_files')->count())->toBe(1);

    event(new OperationCompleted($this->server->uuid, 'delete', true, $this->server->uuid));

    expect(DB::table('quarry_files')->count())->toBe(0)->and(DB::table('quarry_servers')->count())->toBe(0);
});
