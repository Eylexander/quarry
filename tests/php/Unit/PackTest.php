<?php

declare(strict_types=1);

use Quarry\Modpacks\Pack;
use Quarry\Modpacks\PackPath;
use Quarry\Modpacks\PackUnusable;
use Quarry\Modpacks\ZipDirectory;

test('paths that leave the server folder are refused', function (string $path): void {
    expect(PackPath::isSafe($path))->toBeFalse();
})->with(['', '/etc/passwd', '../x', 'mods/../../x', 'mods/..', './x', 'mods//x', 'mods/', 'a\\..\\b', "mods/x\0.jar", "a\nb", '.quarry-pack/x', '.quarry-old/mods/a.jar', str_repeat('a', 300)]);

test('ordinary paths are fine', function (string $path): void {
    expect(PackPath::isSafe($path))->toBeTrue();
})->with(['mods/a.jar', 'config/a b/ü.toml', '.config/x', 'config/..x/y..z', 'a:b']);

/** @param array<string, string> $files */
function zipOf(array $files, string $comment = ''): string
{
    $path = tempnam(sys_get_temp_dir(), 'zip');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($files as $name => $contents) {
        $zip->addFromString($name, $contents);
    }

    $zip->setArchiveComment($comment);
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

test('the list of files is read from the end of an archive', function (): void {
    $zip = zipOf(['a.json' => str_repeat('hello ', 500), 'dir/empty' => '', 'ü.txt' => 'x'], 'a comment');
    $at = ZipDirectory::locate(substr($zip, -ZipDirectory::TAIL));
    $entries = ZipDirectory::entries(substr($zip, $at['offset'], $at['size']), $at['count']);

    expect(array_column($entries, 'size', 'name'))->toBe(['a.json' => 3000, 'dir/empty' => 0, 'ü.txt' => 1])
        ->and($entries[0]['crc'])->toBe(hash('crc32b', str_repeat('hello ', 500)))
        ->and(ZipDirectory::contents($entries[0], substr($zip, $entries[0]['offset'], 200)))->toBe(str_repeat('hello ', 500));
    expect(fn () => ZipDirectory::contents([...$entries[0], 'crc' => '00000000'], substr($zip, $entries[0]['offset'], 200)))->toThrow(PackUnusable::class);
    expect(fn () => ZipDirectory::entries(substr($zip, $at['offset'], 60), $at['count']))->toThrow(PackUnusable::class);
});

test('what is no archive is refused', function (string $bytes): void {
    ZipDirectory::locate($bytes);
})->with(['', 'not a zip', "PK\x05\x06short"])->throws(PackUnusable::class);

$index = fn (array $files): array => ['formatVersion' => 1, 'game' => 'minecraft', 'dependencies' => ['minecraft' => '1.20.1', 'fabric-loader' => '0.18.0'], 'files' => $files];
$file = fn (array $change = []): array => [...['path' => 'mods/a.jar', 'downloads' => ['https://cdn.modrinth.com/a.jar'], 'fileSize' => 5, 'hashes' => ['sha512' => str_repeat('a', 128)]], ...$change];
$entry = fn (string $name, bool $link = false, int $size = 1): array => ['name' => $name, 'size' => $size, 'crc' => '00000000', 'link' => $link];

test('a pack that is unsafe is refused as a whole', function (array $index, array $entries): void {
    Pack::from($index, $entries);
})->with([
    'a download outside the folder' => [$index([$file(['path' => '../a.jar'])]), []],
    'a download from anywhere' => [$index([$file(['downloads' => ['https://evil.test/a.jar']])]), []],
    'an unencrypted download' => [$index([$file(['downloads' => ['http://cdn.modrinth.com/a.jar']])]), []],
    'a download without a hash' => [$index([$file(['hashes' => ['sha1' => 'x']])]), []],
    'an own file outside the folder' => [$index([]), [$entry('overrides/../../x')]],
    'a file that is not used but would be unpacked' => [$index([]), [$entry('../x')]],
    'a link' => [$index([]), [$entry('overrides/config/link', link: true)]],
    'an archive that unpacks to far more' => [$index([]), [$entry('overrides/a', size: 5 * 1024 ** 3)]],
    'another game' => [[...$index([]), 'game' => 'chess'], []],
])->throws(PackUnusable::class);

test('files for servers win, and what only players use is left out', function () use ($index, $entry): void {
    $pack = Pack::from($index([]), array_map($entry, ['modrinth.index.json', 'overrides/', 'overrides/config/a', 'server-overrides/config/a', 'overrides/eula.txt', 'overrides/options.txt', 'overrides/shaderpacks/x.zip', 'client-overrides/config/b']));
    expect(array_map(fn (array $override): string => $override['entry'], $pack->overrides))->toBe(['config/a' => 'server-overrides/config/a']);
});
