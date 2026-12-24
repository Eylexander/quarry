<?php

declare(strict_types=1);

namespace Quarry\Modpacks;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Quarry\Sources\ModrinthSource;
use Quarry\Sources\SourceUnavailable;
use Quarry\Text;

/** Looks into a published modpack by downloading only its description and its list of files. */
final class PackReader
{
    private const string INDEX = 'modrinth.index.json';

    private const int MAX_INDEX = 20 * 1024 ** 2;

    private const int CACHE_SECONDS = 600;

    public function read(PackVersion $version): Pack
    {
        // Kept as text: names in an archive can be bytes that not every cache can hold.
        ['index' => $index, 'entries' => $entries] = json_decode(
            Cache::remember("quarry:pack:{$version->id}", self::CACHE_SECONDS, fn (): string => json_encode($this->fetch($version), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)),
            true,
        );

        return Pack::from($index, $entries);
    }

    /** @return array{index: array<string, mixed>, entries: list<array{name: string, size: int, crc: string, link: bool}>} */
    private function fetch(PackVersion $version): array
    {
        $directory = ZipDirectory::locate($this->bytes($version, $version->size - ZipDirectory::TAIL, ZipDirectory::TAIL));
        $entries = ZipDirectory::entries($this->bytes($version, $directory['offset'], $directory['size']), $directory['count']);
        $entry = array_find($entries, fn (array $entry): bool => $entry['name'] === self::INDEX) ?? throw new PackUnusable(Text::get('errors.pack_not_modrinth'));
        throw_if(max($entry['size'], $entry['packed']) > self::MAX_INDEX, PackUnusable::class, Text::get('errors.pack_too_large'));

        $bytes = $this->bytes($version, $entry['offset'], ZipDirectory::LOCAL_HEADER + 1024 + $entry['packed']);
        $index = json_decode(ZipDirectory::contents($entry, $bytes), true);
        throw_unless(is_array($index), PackUnusable::class, Text::get('errors.pack_damaged_index'));

        return ['index' => $index, 'entries' => array_map(fn (array $entry): array => array_intersect_key($entry, array_flip(['name', 'size', 'crc', 'link'])), $entries)];
    }

    /** Part of the file. It is cut off where the file starts and ends. */
    private function bytes(PackVersion $version, int $from, int $length): string
    {
        $to = min($version->size, $from + $length) - 1;
        $from = max(0, $from);
        throw_if($to < $from, PackUnusable::class, Text::get('errors.pack_damaged'));
        try {
            $response = Http::withUserAgent(ModrinthSource::userAgent())->connectTimeout(5)->timeout(20)
                ->withOptions(['allow_redirects' => false, 'stream' => true])
                ->withHeaders(['Range' => "bytes={$from}-{$to}"])
                ->get($version->url)->throw();
            // Without this, a host that ignores the range would send the whole file.
            throw_unless($response->status() === 206, ConnectionException::class, 'The file cannot be read in parts.');

            return $response->body();
        } catch (ConnectionException|RequestException $exception) {
            throw new SourceUnavailable($exception);
        }
    }
}
