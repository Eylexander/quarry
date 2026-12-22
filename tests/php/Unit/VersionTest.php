<?php

declare(strict_types=1);

use Quarry\Platform\Platform;
use Quarry\Platform\Software;
use Quarry\Sources\Version;

require_once __DIR__.'/../autoload.php';

function modrinthVersion(array $change = []): array
{
    return [...[
        'id' => 'ver1', 'project_id' => 'proj1', 'version_number' => '1.0', 'version_type' => 'release',
        'date_published' => '2026-01-10T00:00:00Z', 'loaders' => ['fabric'], 'game_versions' => ['1.20.1'],
        'environment' => 'client_and_server', 'dependencies' => [],
        'files' => [modrinthFile('mod-1.0.jar', ['primary' => true])],
    ], ...$change];
}

function modrinthFile(string $name, array $change = []): array
{
    return [...['filename' => $name, 'url' => "https://cdn.modrinth.com/data/proj1/versions/ver1/{$name}", 'size' => 10, 'primary' => false, 'file_type' => null, 'hashes' => ['sha512' => str_repeat('a', 128)]], ...$change];
}

test('a version runs on the loaders and the Minecraft version it names', function (array $change, Software $software, bool $runs): void {
    expect(Version::fromModrinth(modrinthVersion($change))->runsOn(new Platform($software, '1.20.1')))->toBe($runs);
})->with([
    'same loader' => [[], Software::Fabric, true],
    'Quilt runs Fabric mods' => [[], Software::Quilt, true],
    'Fabric does not run Quilt mods' => [['loaders' => ['quilt']], Software::Fabric, false],
    'Paper runs Bukkit plugins' => [['loaders' => ['bukkit']], Software::Paper, true],
    'Spigot does not run Paper plugins' => [['loaders' => ['paper']], Software::Spigot, false],
    'another Minecraft version' => [['game_versions' => ['1.21']], Software::Fabric, false],
    'made for the game itself, not for servers' => [['environment' => 'client_only'], Software::Fabric, false],
    'an older version that does not say where it runs' => [['environment' => null], Software::Fabric, true],
    'nothing that can be installed' => [['files' => []], Software::Fabric, false],
]);

test('the main jar is chosen among the files', function (): void {
    $version = Version::fromModrinth(modrinthVersion(['files' => [
        modrinthFile('mod-sources.jar', ['file_type' => 'sources-jar']),
        modrinthFile('mod.zip'),
        modrinthFile('mod.jar'),
        modrinthFile('main.jar', ['primary' => true]),
    ]]));
    expect($version->file['name'])->toBe('main.jar');
});

test('files with an unsafe name or from another host are refused', function (array $file): void {
    expect(Version::fromModrinth(modrinthVersion(['files' => [[...modrinthFile('mod.jar', ['primary' => true]), ...$file]]]))->file)->toBeNull();
})->with([
    'parent folder' => [['filename' => '../mod.jar']],
    'subfolder' => [['filename' => 'a/mod.jar']],
    'backslash' => [['filename' => 'a\\mod.jar']],
    'hidden' => [['filename' => '.mod.jar']],
    'line break' => [['filename' => "mod\n.jar"]],
    'trailing line break' => [['filename' => "mod.jar\n"]],
    'too long' => [['filename' => str_repeat('a', 250).'.jar']],
    'not a jar' => [['filename' => 'mod.exe']],
    'plain HTTP' => [['url' => 'http://cdn.modrinth.com/mod.jar']],
    'another host' => [['url' => 'https://cdn.modrinth.com.example.org/mod.jar']],
    'login in the address' => [['url' => 'https://cdn.modrinth.com@example.org/mod.jar']],
    'no hash' => [['hashes' => []]],
    'no size' => [['size' => 0]],
]);

test('a version survives being stored', function (): void {
    $version = Version::fromModrinth(modrinthVersion(['dependencies' => [['project_id' => 'p2', 'version_id' => null, 'file_name' => null, 'dependency_type' => 'required']], 'changelog' => 'long text']));
    expect(Version::fromModrinth(json_decode(json_encode($version->toArray()), true)))->toEqual($version)
        ->and($version->toArray())->not->toHaveKey('changelog');
});

$pick = fn (array ...$versions): ?string => Version::newest(
    array_map(fn (array $change): Version => Version::fromModrinth(modrinthVersion($change)), $versions),
    ['quilt', 'fabric'],
)?->id;

test('the newest version is picked', function () use ($pick): void {
    expect($pick())->toBeNull()
        ->and($pick(['id' => 'old'], ['id' => 'new', 'date_published' => '2026-02-01T00:00:00Z']))->toBe('new');
});

test('of builds published together, the one for the closest loader is picked', function () use ($pick): void {
    expect($pick(
        ['id' => 'q', 'loaders' => ['quilt'], 'date_published' => '2026-01-10T00:00:00Z'],
        ['id' => 'f', 'loaders' => ['fabric'], 'date_published' => '2026-01-10T00:05:00Z'],
    ))->toBe('q');
});

test('an abandoned build for the closest loader does not win', function () use ($pick): void {
    expect($pick(
        ['id' => 'q', 'loaders' => ['quilt'], 'date_published' => '2024-01-10T00:00:00Z'],
        ['id' => 'f', 'loaders' => ['fabric'], 'date_published' => '2026-01-10T00:05:00Z'],
    ))->toBe('f');
});

test('a fix published the same day replaces what it fixes', function () use ($pick): void {
    expect($pick(['id' => 'a'], ['id' => 'b', 'date_published' => '2026-01-10T03:00:00Z']))->toBe('b');
});

test('releases come before betas and betas before alphas', function (): void {
    $stable = fn (string ...$channels): array => array_map(
        fn (Version $version): string => $version->channel,
        Version::mostStable(array_map(fn (string $channel): Version => Version::fromModrinth(modrinthVersion(['version_type' => $channel])), $channels)),
    );
    expect($stable('alpha', 'release', 'beta', 'release'))->toBe(['release', 'release'])
        ->and($stable('alpha', 'beta'))->toBe(['beta'])
        ->and($stable('alpha'))->toBe(['alpha'])
        ->and($stable())->toBe([]);
});
