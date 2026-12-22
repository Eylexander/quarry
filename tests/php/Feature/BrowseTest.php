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
});

/** @return array<string, mixed> what Modrinth was asked */
function searchSent(FakeWorld $world): array
{
    parse_str((string) parse_url($world->modrinthRequests[0]->url(), PHP_URL_QUERY), $query);

    return [...$query, 'facets' => json_decode($query['facets'], true)];
}

test('a search only finds what runs on this server', function (): void {
    $this->world->search = ['total_hits' => 45, 'hits' => [['project_id' => 'lith', 'title' => 'Lithium', 'description' => 'Fast', 'author' => 'someone', 'downloads' => 9, 'icon_url' => null, 'slug' => 'lithium']]];

    $this->actingAs($this->user)->getJson("{$this->url}/browse?query=lith&sort=downloads&page=2")->assertOk()->assertExactJson([
        'items' => [['id' => 'lith', 'title' => 'Lithium', 'description' => 'Fast', 'author' => 'someone', 'downloads' => 9, 'icon' => null, 'url' => 'https://modrinth.com/project/lith']],
        'page' => 2, 'per_page' => 20, 'total' => 45,
    ]);

    $sent = searchSent($this->world);
    expect($sent['query'])->toBe('lith')->and($sent['index'])->toBe('downloads')->and($sent['offset'])->toBe('20')
        ->and($sent['facets'])->toBe([['project_type:mod'], ['categories:fabric'], ['versions:1.20.1'], ['environment!=client_only'], ['environment!=singleplayer_only']]);
});

test('a plugin server is offered plugins for every loader it accepts', function (): void {
    useEgg($this->server, 'Paper');
    $this->world->put('logs/latest.log', '[05:00:41] [ServerMain/INFO]: [bootstrap] Loading Paper 1.21.4-232-ver/1.21.4@12d8fe0 (2025-06-09T10:15:42Z) for Minecraft 1.21.4');
    $this->actingAs($this->user)->getJson("{$this->url}/browse")->assertOk();

    expect(array_slice(searchSent($this->world)['facets'], 0, 2))->toBe([['project_type:plugin'], ['categories:paper', 'categories:spigot', 'categories:bukkit']]);
});

test('browsing needs a known Minecraft version', function (): void {
    unset($this->world->files['logs/latest.log']);
    $this->actingAs($this->user)->getJson("{$this->url}/browse")->assertStatus(409);
    expect($this->world->modrinthRequests)->toBe([]);
});

test('Modrinth being down is reported as such', function (): void {
    $this->world->modrinthDown = true;
    $response = $this->actingAs($this->user)->getJson("{$this->url}/browse")->assertStatus(502);
    expect($response->json('errors.0.detail'))->toContain('Modrinth');
});

test('versions are listed newest first, without those that do not run here', function (): void {
    $this->world->release('lith', 'old', ['published' => '2025-01-01T00:00:00Z', 'number' => '1.0']);
    $this->world->release('lith', 'new', ['published' => '2026-01-01T00:00:00Z', 'number' => '2.0', 'channel' => 'beta']);
    $this->world->release('lith', 'client', ['environment' => 'client_only']);
    $this->world->release('lith', 'other', ['minecraft' => ['1.21']]);

    $this->actingAs($this->user)->getJson("{$this->url}/projects/lith/versions")->assertOk()->assertExactJson([
        ['id' => 'new', 'version' => '2.0', 'channel' => 'beta', 'published' => '2026-01-01T00:00:00Z'],
        ['id' => 'old', 'version' => '1.0', 'channel' => 'release', 'published' => '2025-01-01T00:00:00Z'],
    ]);
    $this->getJson("{$this->url}/projects/nothing/versions")->assertNotFound();
    $this->getJson("{$this->url}/projects/a%2Fb/versions")->assertNotFound();
});

test('browsing needs the content permission', function (): void {
    [$user, $server] = $this->generateTestAccount(['ext.quarry.view']);
    useEgg($server, 'Fabric');
    $url = "/api/client/servers/{$server->uuid}/extensions/quarry";
    $this->actingAs($user)->getJson("{$url}/browse")->assertForbidden();
    $this->getJson("{$url}/projects/lith/versions")->assertForbidden();
});
