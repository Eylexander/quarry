<?php

declare(strict_types=1);

namespace Quarry\Sources;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Facades\Extensions;
use Quarry\Platform\Platform;
use Quarry\Text;

/**
 * Mods and plugins from CurseForge, if the panel's administrator entered an API key. Its ids are
 * numbers, which get a prefix here so that they cannot be mistaken for Modrinth's.
 *
 * Every method throws SourceUnavailable when CurseForge cannot be reached or refuses.
 */
final class CurseForgeSource
{
    public const string ID = 'curseforge';

    public const string KEY = 'curseforge_key';

    private const string PREFIX = 'cf-';

    private const string SITE = 'https://www.curseforge.com/';

    private const int MINECRAFT = 432;

    private const int PLUGINS = 5;

    private const int MODS = 6;

    private const array LOADERS = ['fabric' => 4, 'quilt' => 5];

    private const array ALL_LOADERS = ['forge', 'fabric', 'quilt', 'neoforge'];

    /** Without words to match, the most popular ones come first. */
    private const array SORTS = ['relevance' => 2, 'downloads' => 6, 'updated' => 3, 'newest' => 11];

    private const array CHANNELS = [1 => 'release', 2 => 'beta', 3 => 'alpha'];

    private const array DEPENDENCIES = [1 => 'embedded', 2 => 'optional', 3 => 'required', 5 => 'incompatible', 6 => 'embedded'];

    private const int SHA1 = 1;

    /** A search ends here, however many there are. */
    private const int MAX_RESULTS = 10_000;

    private const int BATCH = 50;

    private const int SEARCH_CACHE_SECONDS = 60;

    private const int PROJECT_CACHE_SECONDS = 3600;

    /** Whether this is the id of a project or version from here. */
    public static function owns(string $id): bool
    {
        return preg_match('/^'.self::PREFIX.'\d{1,18}$/D', $id) === 1;
    }

    public function isEnabled(): bool
    {
        return $this->key() !== '';
    }

    /**
     * @param  list<int>  $fingerprints
     * @return array<int, array{project_id: string, version_id: string, version: string, details: array<string, mixed>, title: string|null, icon_url: string|null}> by fingerprint; unknown ones are left out
     */
    public function identify(array $fingerprints): array
    {
        $files = [];
        foreach (array_chunk($fingerprints, self::BATCH) as $batch) {
            $answer = $this->send(fn (PendingRequest $request): Response => $request->post('/fingerprints/'.self::MINECRAFT, ['fingerprints' => $batch]));
            foreach ($answer['data']['exactMatches'] ?? [] as $match) {
                $files[$match['file']['fileFingerprint']] ??= $match['file'];
            }
        }

        $versions = $this->read(array_values($files));
        $facts = $this->facts(array_map(fn (Version $version): string => $version->projectId, $versions));
        $found = [];
        foreach (array_keys($files) as $i => $fingerprint) {
            $version = $versions[$i];
            $found[$fingerprint] = [
                'project_id' => $version->projectId,
                'version_id' => $version->id,
                'version' => $version->number,
                'details' => $version->toArray(),
                'title' => $facts[$version->projectId]['title'] ?? null,
                'icon_url' => $facts[$version->projectId]['icon'] ?? null,
            ];
        }

        return $found;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{id: string, title: string, icon: string|null, url: string}> by id
     */
    public function projects(array $ids): array
    {
        return array_map(fn (array $facts): array => array_diff_key($facts, ['plugin' => true]), $this->facts($ids));
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function search(Platform $platform, string $query, string $sort, int $page): array
    {
        $isMods = $platform->software->folder() === 'mods';
        $parameters = array_filter([
            'gameId' => self::MINECRAFT,
            'classId' => $isMods ? self::MODS : self::PLUGINS,
            'gameVersion' => $platform->minecraft,
            // Quilt runs these too, and it can be only one.
            'modLoaderType' => $isMods ? self::LOADERS['fabric'] : null,
            'searchFilter' => $query,
            'sortField' => $query !== '' && $sort === 'relevance' ? null : self::SORTS[$sort],
            'sortOrder' => 'desc',
            'index' => ($page - 1) * ModrinthSource::PER_PAGE,
            'pageSize' => ModrinthSource::PER_PAGE,
        ], fn (mixed $value): bool => $value !== null && $value !== '');

        return Cache::remember('quarry:cf-search:'.sha1(json_encode($parameters, JSON_THROW_ON_ERROR)), self::SEARCH_CACHE_SECONDS, function () use ($parameters): array {
            $answer = $this->send(fn (PendingRequest $request): Response => $request->get('/mods/search', $parameters));

            return ['total' => min($answer['pagination']['totalCount'], self::MAX_RESULTS), 'items' => array_map(fn (array $mod): array => [
                'id' => self::PREFIX.$mod['id'],
                'title' => $mod['name'],
                'description' => $mod['summary'] ?? '',
                'author' => $mod['authors'][0]['name'] ?? '',
                'downloads' => (int) $mod['downloadCount'],
                'icon' => $mod['logo']['thumbnailUrl'] ?? null,
                'url' => self::page($mod),
                // Their authors do not let other programs download them.
                'blocked' => ($mod['allowModDistribution'] ?? true) === false,
            ], $answer['data'])];
        });
    }

    /** @return list<Version>|null what is for this platform, including what has to be downloaded by hand; null when there is no such project */
    public function versionsOf(string $projectId, Platform $platform): ?array
    {
        if (! $this->isEnabled()) {
            return null;
        }

        $files = [];
        $loaders = $platform->software->folder() === 'mods' ? array_map(fn (string $loader): int => self::LOADERS[$loader], $platform->software->loaders()) : [null];
        foreach ($loaders as $loader) {
            $answer = $this->send(fn (PendingRequest $request): Response => $request->get('/mods/'.self::number($projectId).'/files', [
                'gameVersion' => $platform->minecraft,
                ...($loader === null ? [] : ['modLoaderType' => $loader]),
                'pageSize' => self::BATCH,
            ]), missing: true);
            if ($answer === null) {
                return null;
            }

            $files += array_column($answer['data'], null, 'id');
        }

        return array_values(array_filter($this->read(array_values($files)), fn (Version $version): bool => $version->suits($platform)));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, Version> by id; unknown ids are left out
     */
    public function versions(array $ids): array
    {
        $files = [];
        foreach (array_chunk($this->isEnabled() ? array_map(self::number(...), array_values(array_unique($ids))) : [], self::BATCH) as $batch) {
            array_push($files, ...$this->send(fn (PendingRequest $request): Response => $request->post('/mods/files', ['fileIds' => $batch]))['data']);
        }

        $versions = $this->read($files);

        return array_combine(array_map(fn (Version $version): string => $version->id, $versions), $versions);
    }

    /**
     * The latest version of these projects in each channel.
     *
     * @param  list<string>  $projectIds
     * @return array<string, list<Version>> by project
     */
    public function latest(array $projectIds, Platform $platform): array
    {
        $loaders = array_intersect_key(self::LOADERS, array_flip($platform->software->loaders()));
        $ids = [];
        foreach ($this->mods($projectIds) as $mod) {
            foreach ($mod['latestFilesIndexes'] ?? [] as $file) {
                if ($file['gameVersion'] === $platform->minecraft && ($mod['classId'] === self::PLUGINS || in_array($file['modLoader'] ?? null, $loaders, true))) {
                    $ids[] = self::PREFIX.$file['fileId'];
                }
            }
        }

        $latest = [];
        foreach ($this->versions($ids) as $version) {
            $latest[$version->projectId][] = $version;
        }

        return $latest;
    }

    /**
     * @param  list<array<string, mixed>>  $files  as CurseForge sends them
     * @return list<Version>
     */
    private function read(array $files): array
    {
        $required = fn (array $file): array => array_filter($file['dependencies'] ?? [], fn (array $dependency): bool => $dependency['relationType'] === 3);
        $facts = $this->facts(array_map(fn (int $id): string => self::PREFIX.$id, [
            ...array_column($files, 'modId'),
            ...array_merge(...array_map(fn (array $file): array => array_column($required($file), 'modId'), $files)),
        ]));

        return array_map(fn (array $file): Version => $this->version($file, $facts), $files);
    }

    /**
     * @param  array<string, mixed>  $file
     * @param  array<string, array<string, mixed>>  $facts  about its project and the ones it requires
     */
    private function version(array $file, array $facts): Version
    {
        $project = $facts[self::PREFIX.$file['modId']] ?? null;
        // Versions of the game, loaders and sides are all in one list.
        $tags = array_map(strtolower(...), $file['gameVersions'] ?? []);
        $hashes = array_column($file['hashes'] ?? [], 'value', 'algo');

        return Version::fromModrinth([
            'id' => self::PREFIX.$file['id'],
            'project_id' => self::PREFIX.$file['modId'],
            'version_number' => (string) preg_replace('/\.jar$/D', '', trim($file['displayName'] ?? '') ?: $file['fileName']),
            'version_type' => self::CHANNELS[$file['releaseType']] ?? 'alpha',
            'date_published' => $file['fileDate'],
            'loaders' => ($project['plugin'] ?? false) ? ['bukkit'] : array_values(array_intersect(self::ALL_LOADERS, $tags)),
            'game_versions' => array_values(array_filter($tags, fn (string $tag): bool => preg_match('/^\d+\.\d/', $tag) === 1)),
            'environment' => in_array('client', $tags, true) && ! in_array('server', $tags, true) ? 'client_only' : null,
            'dependencies' => array_map(fn (array $dependency): array => [
                'project_id' => self::PREFIX.$dependency['modId'],
                'dependency_type' => self::DEPENDENCIES[$dependency['relationType']] ?? 'optional',
                'title' => $facts[self::PREFIX.$dependency['modId']]['title'] ?? null,
            ], $file['dependencies'] ?? []),
            'files' => ($file['downloadUrl'] ?? null) === null ? [] : [[
                'filename' => $file['fileName'],
                // The address given only redirects to this one, and nodes do not follow redirects.
                'url' => str_replace(['://edge.forgecdn.net/', ' '], ['://mediafilez.forgecdn.net/', '%20'], $file['downloadUrl']),
                'size' => $file['fileLength'],
                'hashes' => ['sha1' => strtolower($hashes[self::SHA1] ?? '')],
            ]],
            'page' => $project['url'] ?? self::SITE.'minecraft',
        ]);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{id: string, title: string, icon: string|null, url: string, plugin: bool}> by id
     */
    private function facts(array $ids): array
    {
        $facts = [];
        $unknown = [];
        foreach (array_unique($ids) as $id) {
            $known = Cache::get('quarry:cf-project:'.$id);
            is_array($known) ? $facts[$id] = $known : $unknown[] = $id;
        }

        foreach ($this->mods($unknown) as $mod) {
            $id = self::PREFIX.$mod['id'];
            $facts[$id] = [
                'id' => $id,
                'title' => $mod['name'],
                'icon' => $mod['logo']['thumbnailUrl'] ?? null,
                'url' => self::page($mod),
                'plugin' => ($mod['classId'] ?? null) === self::PLUGINS,
            ];
            Cache::put('quarry:cf-project:'.$id, $facts[$id], self::PROJECT_CACHE_SECONDS);
        }

        return $facts;
    }

    /**
     * @param  list<string>  $ids
     * @return list<array<string, mixed>> as CurseForge sends them
     */
    private function mods(array $ids): array
    {
        $mods = [];
        foreach (array_chunk($this->isEnabled() ? array_map(self::number(...), array_values(array_unique($ids))) : [], self::BATCH) as $batch) {
            array_push($mods, ...$this->send(fn (PendingRequest $request): Response => $request->post('/mods', ['modIds' => $batch]))['data']);
        }

        return $mods;
    }

    /** @param array<string, mixed> $mod */
    private static function page(array $mod): string
    {
        $url = $mod['links']['websiteUrl'] ?? '';

        return str_starts_with($url, self::SITE) ? $url : self::SITE.'minecraft';
    }

    private static function number(string $id): int
    {
        return (int) substr($id, strlen(self::PREFIX));
    }

    private function key(): string
    {
        return trim((string) Extensions::settings('quarry')->get(self::KEY));
    }

    /**
     * @param  callable(PendingRequest): Response  $send
     * @return ($missing is true ? array<mixed>|null : array<mixed>) null for a 404 when $missing is set
     */
    private function send(callable $send, bool $missing = false): ?array
    {
        try {
            $response = $send(Http::baseUrl('https://api.curseforge.com/v1')
                ->withUserAgent(ModrinthSource::userAgent())
                ->withHeaders(['x-api-key' => $this->key()])
                ->withOptions(['allow_redirects' => false])
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(15));

            return $missing && $response->notFound() ? null : $response->throw()->json();
        } catch (RequestException $exception) {
            throw new SourceUnavailable($exception, in_array($exception->response->status(), [401, 403], true)
                ? Text::get('errors.curseforge_key')
                : Text::get('errors.curseforge_away'));
        } catch (ConnectionException $exception) {
            throw new SourceUnavailable($exception, Text::get('errors.curseforge_away'));
        }
    }
}
