<?php

declare(strict_types=1);

namespace Quarry\Content;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Quarry\Models\ContentFile;
use Quarry\Platform\Platform;
use Quarry\Sources\ModrinthSource;
use Quarry\Sources\Version;

final readonly class UpdateChecker
{
    private const int CACHE_SECONDS = 900;

    public function __construct(private ModrinthSource $source) {}

    /**
     * @param  Collection<int, ContentFile>  $files
     * @return list<array{path: string, version_id: string, version: string}>
     */
    public function check(Platform $platform, Collection $files): array
    {
        $files = $files->filter(fn (ContentFile $file): bool => $file->status === ContentFile::KNOWN);
        $hashes = $files->pluck('sha512')->unique()->sort()->values()->all();
        $key = 'quarry:updates:'.sha1(implode(',', [$platform->software->value, $platform->minecraft, ...$hashes]));
        $updates = Cache::remember($key, self::CACHE_SECONDS, fn (): array => $this->find($platform, $files));

        return $files->filter(fn (ContentFile $file): bool => isset($updates[$file->sha512]))
            ->map(fn (ContentFile $file): array => ['path' => $file->path, ...$updates[$file->sha512]])
            ->values()->all();
    }

    /**
     * @param  Collection<int, ContentFile>  $files
     * @return array<string, array{version_id: string, version: string}> by hash
     */
    private function find(Platform $platform, Collection $files): array
    {
        $installed = $files->keyBy('sha512')->map(fn (ContentFile $file): ?Version => $file->release())->filter();

        // Who runs a beta wants newer betas; who runs a release does not.
        $candidates = $installed->map(fn (): array => [])->all();
        foreach ($installed->groupBy(fn (Version $version): string => $version->channel, preserveKeys: true) as $channel => $versions) {
            $channels = array_slice(Version::CHANNELS, 0, 1 + (int) array_search($channel, Version::CHANNELS, true));
            // Asked per loader, because the answer only holds the very latest file, and that may be
            // the same version built for another loader.
            foreach ($platform->software->loaders() as $loader) {
                foreach ($this->source->latest($versions->keys()->all(), $loader, (string) $platform->minecraft, $channels) as $hash => $version) {
                    $candidates[$hash][] = $version;
                }
            }
        }

        $updates = [];
        foreach ($installed as $hash => $version) {
            $newer = array_filter($candidates[$hash], fn (Version $other): bool => $other->runsOn($platform) && $other->publishedAt() > $version->publishedAt());
            $newest = Version::newest([$version, ...array_values($newer)], $platform->software->loaders());
            if ($newest->id !== $version->id) {
                $updates[$hash] = ['version_id' => $newest->id, 'version' => $newest->number];
            }
        }

        return $updates;
    }
}
