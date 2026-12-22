<?php

declare(strict_types=1);

use Quarry\Platform\LogReader;

require_once __DIR__.'/../autoload.php';

test('the server log identifies the software and version', function (string $log, ?string $software, ?string $version): void {
    $found = LogReader::read($log);

    expect($found?->software)->toBe($software)
        ->and($found?->minecraft)->toBe($version);
})->with(require __DIR__.'/../fixtures/logs.php');

test('a player cannot spoof the version through chat', function (): void {
    $log = "[12:00:00] [main/INFO]: Loading Minecraft 1.20.1 with Fabric Loader 0.18.6\n"
        .'[12:05:00] [Server thread/INFO]: <Steve> Loading Minecraft 1.8 with Quilt Loader 0.1';

    expect(LogReader::read($log)?->software)->toBe('fabric')
        ->and(LogReader::read($log)?->minecraft)->toBe('1.20.1')
        ->and(LogReader::read('[12:05:00] [Server thread/INFO]: <Steve> Loading Minecraft 1.8 with Quilt Loader 0.1'))->toBeNull();
});
