<?php

declare(strict_types=1);

namespace Quarry\Sources;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Quarry\Modpacks\PackVersion;
use Quarry\Platform\Platform;
use Quarry\Platform\Software;

/** Every method throws SourceUnavailable when Modrinth cannot be reached or refuses. */
final class ModrinthSource
{
    public const string ID = 'modrinth';

    public const array SORTS = ['relevance', 'downloads', 'updated', 'newest'];

    public const int PER_PAGE = 20;

    private const int BATCH = 100;

    private const int SEARCH_CACHE_SECONDS = 60;

    /** Modrinth asks for a name it can recognise. It gets no user, server or panel details. */
    public static function userAgent(): string
    {
        static $version = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/extension.json'))->version;

        return "quarry-pterodactyl/{$version} (+https://github.com/Eylexander/quarry)";
    }

    public static function projectUrl(string $id): string
    {
        return 'https://modrinth.com/project/'.$id;
    }

    /**
     * Finds out which published versions these files are.
     *
     * @param  list<string>  $hashes  SHA-512
     * @return array<string, array{project_id: string, version_id: string, version: string, details: array<string, mixed>, title: string|null, icon_url: string|null}> by hash; files Modrinth does not have are left out
     */
    public function identify(array $hashes): array
    {
        $versions = [];
        foreach (array_chunk($hashes, self::BATCH) as $batch) {
            $found = $this->send(fn (PendingRequest $request): Response => $request->post('/version_files', ['hashes' => $batch, 'algorithm' => 'sha512']));
            $versions += array_map(Version::fromModrinth(...), $found);
        }

        $projects = $this->projects(array_values(array_map(fn (Version $version): string => $version->projectId, $versions)));

        return array_map(fn (Version $version): array => [
            'project_id' => $version->projectId,
            'version_id' => $version->id,
            'version' => $version->number,
            'details' => $version->toArray(),
            'title' => $projects[$version->projectId]['title'] ?? null,
            'icon_url' => $projects[$version->projectId]['icon'] ?? null,
        ], $versions);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{id: string, title: string, icon: string|null, url: string}> by id
     */
    public function projects(array $ids): array
    {
        $projects = [];
        foreach (array_chunk(array_values(array_unique($ids)), self::BATCH) as $batch) {
            foreach ($this->send(fn (PendingRequest $request): Response => $request->get('/projects', ['ids' => $this->list($batch)])) as $project) {
                $projects[$project['id']] = ['id' => $project['id'], 'title' => $project['title'], 'icon' => $project['icon_url'] ?? null, 'url' => self::projectUrl($project['id'])];
            }
        }

        return $projects;
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function search(Platform $platform, string $query, string $sort, int $page): array
    {
        return $this->find(rtrim($platform->software->folder(), 's'), $platform->software, $platform->minecraft, $query, $sort, $page);
    }

    /**
     * @param  string|null  $minecraft  null for any version
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function searchPacks(Software $software, ?string $minecraft, string $query, string $sort, int $page): array
    {
        return $this->find('modpack', $software, $minecraft, $query, $sort, $page);
    }

    /** @return list<PackVersion>|null for servers, the newest first; null when there is no such project */
    public function packVersions(string $projectId, Software $software): ?array
    {
        $versions = $this->send(fn (PendingRequest $request): Response => $request->get('/project/'.rawurlencode($projectId).'/version', [
            'loaders' => $this->list($software->loaders()),
            'include_changelog' => 'false',
        ]), missing: true);
        if ($versions === null) {
            return null;
        }

        $packs = array_values(array_filter(array_map(PackVersion::fromModrinth(...), $versions)));
        usort($packs, fn (PackVersion $a, PackVersion $b): int => $b->published <=> $a->published);

        return $packs;
    }

    public function packVersion(string $id): ?PackVersion
    {
        $found = $this->send(fn (PendingRequest $request): Response => $request->get('/versions', ['ids' => $this->list([$id])]));

        return $found === [] ? null : PackVersion::fromModrinth($found[0]);
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    private function find(string $type, Software $software, ?string $minecraft, string $query, string $sort, int $page): array
    {
        $facets = $this->list([
            ['project_type:'.$type],
            array_map(fn (string $loader): string => 'categories:'.$loader, $software->loaders()),
            ...($minecraft === null ? [] : [['versions:'.$minecraft]]),
            ['environment!=client_only'],
            ['environment!=singleplayer_only'],
        ]);
        $parameters = ['query' => $query, 'index' => $sort, 'facets' => $facets, 'offset' => ($page - 1) * self::PER_PAGE, 'limit' => self::PER_PAGE];

        return Cache::remember('quarry:search:'.sha1($this->list($parameters)), self::SEARCH_CACHE_SECONDS, function () use ($parameters): array {
            $found = $this->send(fn (PendingRequest $request): Response => $request->get('/search', $parameters));

            return ['total' => $found['total_hits'], 'items' => array_map(fn (array $hit): array => [
                'id' => $hit['project_id'],
                'title' => $hit['title'],
                'description' => $hit['description'],
                'author' => $hit['author'],
                'downloads' => $hit['downloads'],
                'icon' => $hit['icon_url'] ?? null,
                'url' => self::projectUrl($hit['project_id']),
            ], $found['hits'])];
        });
    }

    /** @return list<Version>|null what runs on this platform, or null when there is no such project */
    public function versionsOf(string $projectId, Platform $platform): ?array
    {
        $versions = $this->send(fn (PendingRequest $request): Response => $request->get('/project/'.rawurlencode($projectId).'/version', [
            'loaders' => $this->list($platform->software->loaders()),
            'game_versions' => $this->list([$platform->minecraft]),
            'include_changelog' => 'false',
        ]), missing: true);

        return $versions === null ? null : array_values(array_filter(
            array_map(Version::fromModrinth(...), $versions),
            fn (Version $version): bool => $version->runsOn($platform),
        ));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, Version> by id; unknown ids are left out
     */
    public function versions(array $ids): array
    {
        $versions = [];
        foreach (array_chunk(array_values(array_unique($ids)), self::BATCH) as $batch) {
            foreach ($this->send(fn (PendingRequest $request): Response => $request->get('/versions', ['ids' => $this->list($batch)])) as $version) {
                $versions[$version['id']] = Version::fromModrinth($version);
            }
        }

        return $versions;
    }

    /**
     * The latest version of the projects these files belong to.
     *
     * @param  list<string>  $hashes  SHA-512
     * @param  list<string>  $channels
     * @return array<string, Version> by the hash that was asked about
     */
    public function latest(array $hashes, string $loader, string $minecraft, array $channels): array
    {
        $latest = [];
        foreach (array_chunk($hashes, self::BATCH) as $batch) {
            $latest += array_map(Version::fromModrinth(...), $this->send(fn (PendingRequest $request): Response => $request->post('/version_files/update', [
                'hashes' => $batch, 'algorithm' => 'sha512', 'loaders' => [$loader], 'game_versions' => [$minecraft], 'version_types' => $channels,
            ])));
        }

        return $latest;
    }

    /** @param array<mixed> $values */
    private function list(array $values): string
    {
        return json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  callable(PendingRequest): Response  $send
     * @return ($missing is true ? array<mixed>|null : array<mixed>) null for a 404 when $missing is set
     */
    private function send(callable $send, bool $missing = false): ?array
    {
        try {
            $response = $send(Http::baseUrl('https://api.modrinth.com/v2')
                ->withUserAgent(self::userAgent())
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(15));

            return $missing && $response->notFound() ? null : $response->throw()->json();
        } catch (ConnectionException|RequestException $exception) {
            throw new SourceUnavailable($exception);
        }
    }
}
