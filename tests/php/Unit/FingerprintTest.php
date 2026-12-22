<?php

declare(strict_types=1);

use Quarry\Sources\Fingerprint;

function fingerprintOf(string $contents): int
{
    $path = (string) tempnam(sys_get_temp_dir(), 'print');
    file_put_contents($path, $contents);
    try {
        return Fingerprint::of($path);
    } finally {
        unlink($path);
    }
}

dataset('fingerprints', [
    [fn (): string => '', 1540447798],
    [fn (): string => 'a', 626045324],
    [fn (): string => 'abcd', 3376380438],
    [fn (): string => 'abcdefg', 184182053],
    [fn (): string => str_repeat("\xFF\x00 q", 200_000), 3915912379],
]);

// Worked out with another implementation, which gives what CurseForge publishes for real files.
test('fingerprints are the ones CurseForge uses', function (string $contents, int $fingerprint): void {
    expect(fingerprintOf($contents))->toBe($fingerprint);
})->with('fingerprints');

test('whitespace does not count', function (): void {
    expect(fingerprintOf("a b\tc\r\nd"))->toBe(fingerprintOf('abcd'));
});
