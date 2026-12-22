<?php

declare(strict_types=1);

namespace Quarry\Content;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Quarry\Models\ContentFile;
use Quarry\Platform\Platform;
use Quarry\Sources\CurseForgeSource;
use Quarry\Sources\ModrinthSource;
use Quarry\Sources\SourceUnavailable;
use Quarry\Sources\Version;

final readonly class UpdateChecker
{
    private const int CACHE_SECONDS = 900;

    public function __construct(private ModrinthSource $modrinth, private CurseForgeSource $curseforge) {}

    /**
     * @param  Collection<int, ContentFile>  $files
     * @return list<array{path: string, version_id: string, version: string, url?: string}> with an address for what has to be downloaded by hand
     */
    public function check(Platform $platform, Collection $files): array
    {
        [$curseforge, $modrinth] = $files->filter(fn (ContentFile $file): bool => $file->status === ContentFile::KNOWN)
            ->partition(fn (ContentFile $file): bool => CurseForgeSource::owns((string) $file->project_id));
        $updates = $this->find($platform, $modrinth, $this->onModrinth(...));
        if ($curseforge->isNotEmpty() && $this->curseforge->isEnabled()) {
            try {
                $updates += $this->find($platform, $curseforge, $this->onCurseForge(...));
            } catch (SourceUnavailable $exception) {
                // Those from Modrinth are still worth showing.
                report($exception);
            }
        }

        return $files->filter(fn (ContentFile $file): bool => isset($updates[$file->version_id]))
            ->map(fn (ContentFile $file): array => ['path' => $file->path, ...$updates[$file->version_id]])
            ->values()->all();
    }

    /**
     * @param  Collection<int, ContentFile>  $files
     * @param  callable(Platform, Collection<int, ContentFile>, Collection<string, Version>): array<string, list<Version>>  $candidates
     * @return array<string, array{version_id: string, version: string, url?: string}> by installed version
     */
    private function find(Platform $platform, Collection $files, callable $candidates): array
    {
        $key = 'quarry:updates:'.sha1(implode(',', [$platform->software->value, $platform->minecraft, ...$files->pluck('version_id')->unique()->sort()->values()->all()]));

        return Cache::remember($key, self::CACHE_SECONDS, function () use ($platform, $files, $candidates): array {
            $installed = $files->keyBy('version_id')->map(fn (ContentFile $file): ?Version => $file->release())->filter();
            $candidates = $candidates($platform, $files, $installed);
            $updates = [];
            foreach ($installed as $id => $version) {
                $newer = array_filter($candidates[$id] ?? [], fn (Version $other): bool => ($other->runsOn($platform) || ($other->suits($platform) && $other->manualDownload() !== null))
                    && in_array($other->channel, $this->channels($version->channel), true)
                    && $other->publishedAt() > $version->publishedAt());
                $newest = Version::newest([$version, ...array_values($newer)], $platform->software->loaders());
                if ($newest->id !== $version->id) {
                    $url = $newest->manualDownload();
                    $updates[$id] = ['version_id' => $newest->id, 'version' => $newest->number, ...($url === null ? [] : ['url' => $url])];
                }
            }

            return $updates;
        });
    }

    /**
     * @param  Collection<int, ContentFile>  $files
     * @param  Collection<string, Version>  $installed
     * @return array<string, list<Version>>
     */
    private function onModrinth(Platform $platform, Collection $files, Collection $installed): array
    {
        $ids = $files->pluck('version_id', 'sha512');
        $candidates = [];
        foreach ($installed->groupBy(fn (Version $version): string => $version->channel, preserveKeys: true) as $channel => $versions) {
            $hashes = $ids->filter(fn (string $id): bool => $versions->has($id))->keys()->all();
            // Asked per loader, because the answer only holds the very latest file, and that may be
            // the same version built for another loader.
            foreach ($platform->software->loaders() as $loader) {
                foreach ($this->modrinth->latest($hashes, $loader, (string) $platform->minecraft, $this->channels($channel)) as $hash => $version) {
                    $candidates[$ids[$hash]][] = $version;
                }
            }
        }

        return $candidates;
    }

    /**
     * @param  Collection<int, ContentFile>  $files
     * @param  Collection<string, Version>  $installed
     * @return array<string, list<Version>>
     */
    private function onCurseForge(Platform $platform, Collection $files, Collection $installed): array
    {
        $latest = $this->curseforge->latest($files->pluck('project_id')->unique()->values()->all(), $platform);

        return $installed->map(fn (Version $version): array => $latest[$version->projectId] ?? [])->all();
    }

    /**
     * Who runs a beta wants newer betas; who runs a release does not.
     *
     * @return list<string>
     */
    private function channels(string $channel): array
    {
        return array_slice(Version::CHANNELS, 0, 1 + (int) array_search($channel, Version::CHANNELS, true));
    }
}
