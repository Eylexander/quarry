<?php

declare(strict_types=1);

use Quarry\Platform\EggReader;

require_once __DIR__.'/../autoload.php';

test('the egg gives a fallback when the log says nothing', function (string $egg, array $variables, ?string $software, ?string $version): void {
    $found = EggReader::read($egg, $variables);

    expect($found?->software)->toBe($software)
        ->and($found?->minecraft)->toBe($version);
})->with([
    'fixed version' => ['Paper', ['MINECRAFT_VERSION' => '26.3', 'BUILD_NUMBER' => 'latest'], 'paper', '26.3'],
    'latest is not a version' => ['Paper', ['MINECRAFT_VERSION' => 'latest'], 'paper', null],
    'fabric by name' => ['Fabric', ['MC_VERSION' => '1.20.1'], 'fabric', '1.20.1'],
    'fabric by variables' => ['My modded egg', ['MC_VERSION' => '1.20.1', 'FABRIC_VERSION' => 'latest'], 'fabric', '1.20.1'],
    'spigot uses its own variable' => ['Spigot', ['DL_VERSION' => '1.20.4'], 'spigot', '1.20.4'],
    'purpur is not paper' => ['Purpur', ['MINECRAFT_VERSION' => '1.21.4'], 'purpur', '1.21.4'],
    'velocity is a proxy' => ['Velocity', ['VELOCITY_VERSION' => 'latest'], 'velocity', null],
    'neoforge is not forge' => ['NeoForge', ['MC_VERSION' => '1.21.1'], 'neoforge', '1.21.1'],
    'another game' => ['Project Zomboid', ['SERVER_NAME' => 'x'], null, null],
    'a database' => ['MariaDB', [], null, null],
]);
