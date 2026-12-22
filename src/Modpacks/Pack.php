<?php

declare(strict_types=1);

namespace Quarry\Modpacks;

use Quarry\Text;

/**
 * What is inside a modpack.
 *
 * @phpstan-type PackFile array{path: string, url: string, size: int, sha512: string, server: string}
 * @phpstan-type PackOverride array{entry: string, size: int, crc: string}
 */
final readonly class Pack
{
    private const array LOADERS = ['fabric-loader' => 'fabric', 'quilt-loader' => 'quilt', 'forge' => 'forge', 'neoforge' => 'neoforge'];

    /** Where the format allows files to come from. */
    private const array HOSTS = ['cdn.modrinth.com', 'github.com', 'raw.githubusercontent.com', 'gitlab.com'];

    private const int MAX_UNPACKED = 4 * 1024 ** 3;

    /**
     * @param  list<PackFile>  $files  what has to be downloaded
     * @param  array<string, PackOverride>  $overrides  what the pack brings itself, by path
     */
    public function __construct(
        public string $minecraft,
        public string $loader,
        public string $loaderVersion,
        public array $files,
        public array $overrides,
    ) {}

    /**
     * @param  array<string, mixed>  $index  the contents of modrinth.index.json
     * @param  list<array{name: string, size: int, crc: string, link: bool, ...}>  $entries  everything in the archive
     */
    public static function from(array $index, array $entries): self
    {
        $needs = $index['dependencies'] ?? [];
        $loader = array_key_first(array_intersect_key(self::LOADERS, $needs));
        if (($index['game'] ?? null) !== 'minecraft' || ($index['formatVersion'] ?? null) !== 1 || ! is_string($needs['minecraft'] ?? null) || $loader === null) {
            throw new PackUnusable(Text::get('errors.pack_kind'));
        }

        return new self($needs['minecraft'], self::LOADERS[$loader], (string) $needs[$loader], self::files($index['files'] ?? []), self::overrides($entries));
    }

    /**
     * @param  list<array<string, mixed>>  $listed
     * @return list<PackFile>
     */
    private static function files(array $listed): array
    {
        $files = [];
        foreach ($listed as $file) {
            $path = $file['path'] ?? '';
            throw_unless(is_string($path) && PackPath::isSafe($path) && mb_check_encoding($path, 'UTF-8'), PackUnusable::class, Text::get('errors.pack_unsafe'));
            $url = array_find($file['downloads'] ?? [], fn (mixed $url): bool => is_string($url) && parse_url($url, PHP_URL_SCHEME) === 'https' && in_array(parse_url($url, PHP_URL_HOST), self::HOSTS, true));
            $sha512 = $file['hashes']['sha512'] ?? '';
            throw_unless($url !== null && is_int($file['fileSize'] ?? null) && $file['fileSize'] > 0 && preg_match('/^[0-9a-f]{128}$/D', $sha512) === 1, PackUnusable::class, Text::get('errors.pack_bad_file', ['path' => $path]));
            $files[$path] = ['path' => $path, 'url' => $url, 'size' => $file['fileSize'], 'sha512' => $sha512, 'server' => $file['env']['server'] ?? 'required'];
        }

        return array_values($files);
    }

    /**
     * @param  list<array{name: string, size: int, crc: string, link: bool, ...}>  $entries
     * @return array<string, PackOverride>
     */
    private static function overrides(array $entries): array
    {
        throw_if(array_sum(array_column($entries, 'size')) > self::MAX_UNPACKED, PackUnusable::class, Text::get('errors.pack_too_large'));
        $overrides = ['overrides/' => [], 'server-overrides/' => []];
        foreach ($entries as ['name' => $name, 'size' => $size, 'crc' => $crc, 'link' => $link]) {
            // The node unpacks the whole archive, so this counts for what is not used as well.
            throw_if($link || ! PackPath::isSafe(rtrim($name, '/')), PackUnusable::class, Text::get('errors.pack_unsafe'));
            // Such a name cannot be passed on to the node.
            if (! mb_check_encoding($name, 'UTF-8')) {
                continue;
            }

            foreach (array_keys($overrides) as $folder) {
                $path = substr($name, strlen($folder));
                if (str_starts_with($name, $folder) && $path !== '' && ! str_ends_with($path, '/')) {
                    throw_unless(PackPath::isSafe($path), PackUnusable::class, Text::get('errors.pack_unsafe'));
                    $overrides[$folder][$path] = ['entry' => $name, 'size' => $size, 'crc' => $crc];
                }
            }
        }

        // Accepting Mojang's terms is up to the owner of the server.
        return array_filter(
            [...$overrides['overrides/'], ...$overrides['server-overrides/']],
            fn (string|int $path): bool => ! PackPath::isClientOnly((string) $path) && $path !== 'eula.txt',
            ARRAY_FILTER_USE_KEY,
        );
    }
}
