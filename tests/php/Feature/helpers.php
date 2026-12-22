<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Extension;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Extensions\ExtensionProviderLoader;
use Pterodactyl\Services\Extensions\ExtensionRepository;

const FABRIC_LOG = '[05:00:28] [main/INFO]: Loading Minecraft 1.20.1 with Fabric Loader 0.18.6';
const PAPER_LOG = '[05:00:41] [ServerMain/INFO]: [bootstrap] Loading Paper 26.3-277-ver/26.3@1f0289c (2026-12-12T21:58:22Z) for Minecraft 26.3';

/** Loads Quarry through the panel's own extension loader, as an installed extension is. */
function loadQuarry(): void
{
    expect(Schema::hasTable('quarry_files'))->toBeTrue('Run dev/test.sh, which migrates the test database.');

    config(['extensions.enabled' => true, 'extensions.directory' => getenv('QUARRY_DIR')]);
    app()->forgetInstance(ExtensionRepository::class);
    app()->forgetInstance(ExtensionProviderLoader::class);
    Extension::query()->create(['identifier' => 'quarry', 'version' => '1.0.0', 'enabled' => true]);
    app()->make(ExtensionProviderLoader::class)->registerProviders(app()->make(ExtensionRepository::class)->enabled());

    expect(Extension::query()->where('identifier', 'quarry')->value('error'))->toBeNull();
    Cache::flush();
}

function useEgg(Server $server, string $name, array $features = ['eula']): Server
{
    $egg = Egg::query()->findOrFail($server->egg_id)->replicate(['id', 'uuid']);
    $egg->forceFill(['uuid' => fake()->uuid(), 'name' => $name, 'features' => $features])->save();
    $server->forceFill(['egg_id' => $egg->id])->save();

    return $server->refresh();
}

/** An in-memory Wings node and Modrinth. Every other request fails the test. */
final class FakeWorld
{
    /** @var array<string, string> path => contents */
    public array $files = [];

    /** @var array<string, string> path => modified time */
    public array $modified = [];

    /** @var array<string, array<string, mixed>> sha512 => Modrinth version */
    public array $versions = [];

    /** @var array<string, array<string, mixed>> project id => Modrinth project */
    public array $projects = [];

    /** @var array<string, string> address => contents */
    public array $downloads = [];

    /** @var array<string, mixed> what a Modrinth search answers */
    public array $search = ['hits' => [], 'total_hits' => 0];

    public bool $wingsDown = false;

    /** The node's owner turned off downloads from the internet. */
    public bool $pullDisabled = false;

    /** How much of a pulled file arrives; null for all of it. */
    public ?int $pulledBytes = null;

    /** @var array<string, true> files the server may not open. Wings unpacks a file without permissions if the archive has none for it. */
    public array $locked = [];

    /** @var array<string, int> operation => how many times it still fails, such as ['rename' => 1] */
    public array $failing = [];

    /** @var array<string, mixed> what the node says about the server */
    public array $state = ['state' => 'offline'];

    /** @var list<string> commands sent to the console, in order */
    public array $commands = [];

    /** @var (Closure(string): void)|null what the game does when it gets a command */
    public ?Closure $onCommand = null;

    /** @var array<string, string> name => id of Minecraft accounts */
    public array $accounts = [];

    /** @var list<string> every change made on the node, in order */
    public array $changes = [];

    /** The number of the change that is made but whose answer gets lost, after which the node is away. */
    public ?int $loseAnswerTo = null;

    /** @var (Closure(string): void)|null called after each change on the node */
    public ?Closure $afterChange = null;

    public bool $modrinthDown = false;

    /** @var array<int, array<string, mixed>> id => CurseForge mod */
    public array $cfMods = [];

    /** @var array<int, array<string, mixed>> id => CurseForge file */
    public array $cfFiles = [];

    /** What CurseForge answers instead, such as 403 for a wrong key. */
    public ?int $cfStatus = null;

    /** @var list<Request> */
    public array $cfRequests = [];

    /** How many more downloads the node refuses because it is busy with others. */
    public int $pullsRefused = 0;

    /** @var list<string> the backups that were started */
    public array $backups = [];

    public bool $backupsWork = true;

    /** A folder that exists but cannot be listed. */
    public ?string $listingBroken = null;

    /** @var list<string> paths read from the node, in order */
    public array $reads = [];

    /** @var list<Request> */
    public array $modrinthRequests = [];

    public static function start(): self
    {
        $world = new self;
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $world->answer($request));

        return $world;
    }

    public function put(string $path, string $contents, string $modified = '2026-12-01T10:00:00Z'): void
    {
        $this->files[$path] = $contents;
        $this->modified[$path] = $modified;
    }

    public function publish(string $contents, string $projectId, string $title, string $version): void
    {
        $this->project($projectId, $title);
        $this->release($projectId, 'v-'.$projectId, ['number' => $version, 'contents' => $contents]);
    }

    public function project(string $id, string $title): void
    {
        $this->projects[$id] = ['id' => $id, 'slug' => strtolower($title), 'title' => $title, 'icon_url' => "https://cdn.modrinth.com/data/{$id}/icon.png"];
    }

    /**
     * Publishes a version. Its file can then be downloaded.
     *
     * @param  array{number?: string, contents?: string, file?: string, loaders?: list<string>, minecraft?: list<string>, channel?: string, published?: string, environment?: string, requires?: list<string|array<string, string>>, conflicts?: list<string>}  $options
     */
    public function release(string $projectId, string $id, array $options = []): string
    {
        if (! isset($this->projects[$projectId])) {
            $this->project($projectId, ucfirst($projectId));
        }

        $contents = $options['contents'] ?? "contents of {$id}";
        $file = $options['file'] ?? "{$id}.jar";
        $url = "https://cdn.modrinth.com/data/{$projectId}/versions/{$id}/{$file}";
        $dependency = fn (string $type): Closure => fn (string|array $on): array => ['project_id' => null, 'version_id' => null, 'file_name' => null, ...(is_array($on) ? $on : ['project_id' => $on]), 'dependency_type' => $type];
        $this->downloads[$url] = $contents;
        $this->versions[hash('sha512', $contents)] = [
            'id' => $id, 'project_id' => $projectId, 'version_number' => $options['number'] ?? $id,
            'version_type' => $options['channel'] ?? 'release',
            'date_published' => $options['published'] ?? '2026-01-01T00:00:00Z',
            'loaders' => $options['loaders'] ?? ['fabric'],
            'game_versions' => $options['minecraft'] ?? ['1.20.1'],
            'environment' => $options['environment'] ?? 'client_and_server',
            'dependencies' => [...array_map($dependency('required'), $options['requires'] ?? []), ...array_map($dependency('incompatible'), $options['conflicts'] ?? [])],
            'files' => [['filename' => $file, 'url' => $url, 'size' => strlen($contents), 'primary' => true, 'file_type' => null, 'hashes' => ['sha512' => hash('sha512', $contents)]]],
        ];

        return $id;
    }

    /**
     * Publishes a modpack.
     *
     * @param  list<array{string, string}|array{string, string, string}>  $files  path, contents and what the pack says about servers
     * @param  array<string, string>  $entries  what is in the archive next to its description
     * @param  array<string, mixed>  $options
     */
    public function pack(string $projectId, string $id, array $files, array $entries = [], array $options = []): string
    {
        $index = ['formatVersion' => 1, 'game' => 'minecraft', 'versionId' => $id, 'name' => $projectId, 'files' => [], 'dependencies' => $options['needs'] ?? ['minecraft' => '1.20.1', 'fabric-loader' => '0.18.0']];
        foreach ($files as [$path, $contents]) {
            $url = $options['urls'][$path] ?? 'https://cdn.modrinth.com/data/x/'.basename($path);
            $this->downloads[$url] = $contents;
            $index['files'][] = ['path' => $path, 'downloads' => [$url], 'fileSize' => strlen($contents), 'hashes' => ['sha1' => sha1($contents), 'sha512' => hash('sha512', $contents)]];
        }

        foreach ($files as $i => $file) {
            $index['files'][$i] += isset($file[2]) ? ['env' => ['client' => 'required', 'server' => $file[2]]] : [];
        }

        $path = tempnam(sys_get_temp_dir(), 'pack');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('modrinth.index.json', json_encode($index, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
            if (in_array($name, $options['links'] ?? [], true)) {
                $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0o120777 << 16);
            }
        }

        $zip->close();
        $archive = (string) file_get_contents($path);
        unlink($path);
        $this->release($projectId, $id, ['contents' => $archive, 'file' => "{$id}.mrpack", 'minecraft' => $options['minecraft'] ?? ['1.20.1'], ...array_intersect_key($options, ['environment' => 1, 'published' => 1, 'number' => 1])]);

        return $id;
    }

    /** @param array<string, mixed> $options in CurseForge's own format */
    public function cfMod(int $id, string $name, array $options = []): void
    {
        $this->cfMods[$id] = [...[
            'id' => $id, 'gameId' => 432, 'classId' => 6, 'name' => $name, 'summary' => "About {$name}", 'downloadCount' => 12,
            'links' => ['websiteUrl' => 'https://www.curseforge.com/minecraft/mc-mods/'.strtolower(str_replace(' ', '-', $name))],
            'authors' => [['id' => 1, 'name' => 'someone']], 'logo' => ['thumbnailUrl' => "https://media.forgecdn.net/{$id}.png"], 'allowModDistribution' => true,
        ], ...$options];
    }

    /**
     * Publishes a file on CurseForge.
     *
     * @param  array{contents?: string, blocked?: bool, requires?: list<int>}  $options  and anything in CurseForge's own format
     */
    public function cfFile(int $modId, int $id, string $name, array $options = []): string
    {
        $contents = $options['contents'] ?? "contents of {$id}";
        $path = intdiv($id, 1000).'/'.$id % 1000 .'/'.$name;
        $this->downloads['https://mediafilez.forgecdn.net/files/'.str_replace(' ', '%20', $path)] = $contents;
        $jar = (string) tempnam(sys_get_temp_dir(), 'jar');
        file_put_contents($jar, $contents);
        $this->cfFiles[$id] = [...[
            'id' => $id, 'gameId' => 432, 'modId' => $modId, 'isAvailable' => true, 'displayName' => $name, 'fileName' => $name, 'releaseType' => 1,
            'hashes' => [['value' => sha1($contents), 'algo' => 1], ['value' => md5($contents), 'algo' => 2]],
            'fileDate' => '2026-01-01T00:00:00Z', 'fileLength' => strlen($contents), 'fileFingerprint' => Quarry\Sources\Fingerprint::of($jar),
            'downloadUrl' => ($options['blocked'] ?? false) ? null : 'https://edge.forgecdn.net/files/'.$path,
            'gameVersions' => ['1.20.1', 'Fabric', 'Client', 'Server'],
            'dependencies' => array_map(fn (int $on): array => ['modId' => $on, 'relationType' => 3], $options['requires'] ?? []),
        ], ...array_diff_key($options, ['contents' => 1, 'blocked' => 1, 'requires' => 1])];
        unlink($jar);

        return 'cf-'.$id;
    }

    /** @param array<string, string> $query */
    private function curseforge(string $path, Request $request, array $query): mixed
    {
        if ($this->cfStatus !== null || $request->header('x-api-key') !== ['secret-key']) {
            return Http::response('', $this->cfStatus ?? 403);
        }

        $loaders = ['forge' => 1, 'fabric' => 4, 'quilt' => 5, 'neoforge' => 6];
        $loadersOf = fn (array $file): array => array_values(array_intersect_key($loaders, array_flip(array_map(strtolower(...), $file['gameVersions']))));
        $mods = [];
        foreach ($this->cfMods as $id => $mod) {
            $indexes = [];
            foreach (array_filter($this->cfFiles, fn (array $file): bool => $file['modId'] === $id) as $file) {
                foreach (preg_grep('/^\d/', $file['gameVersions']) ?: [] as $minecraft) {
                    foreach ($loadersOf($file) ?: [null] as $loader) {
                        $key = "{$minecraft} {$loader} {$file['releaseType']}";
                        if (! isset($indexes[$key]) || $this->cfFiles[$indexes[$key]['fileId']]['fileDate'] < $file['fileDate']) {
                            $indexes[$key] = ['gameVersion' => $minecraft, 'fileId' => $file['id'], 'filename' => $file['fileName'], 'releaseType' => $file['releaseType'], 'modLoader' => $loader];
                        }
                    }
                }
            }

            $mods[$id] = [...$mod, 'latestFilesIndexes' => array_values($indexes)];
        }

        if (preg_match('#^/v1/mods/(\d+)/files$#', $path, $match) === 1) {
            return isset($mods[(int) $match[1]])
                ? Http::response(['data' => array_values(array_filter($this->cfFiles, fn (array $file): bool => $file['modId'] === (int) $match[1]
                    && in_array($query['gameVersion'], $file['gameVersions'], true)
                    && (! isset($query['modLoaderType']) || in_array((int) $query['modLoaderType'], $loadersOf($file), true))))])
                : Http::response('', 404);
        }

        return match ($path) {
            '/v1/mods/search' => Http::response(['data' => array_values($mods), 'pagination' => ['index' => 0, 'pageSize' => 20, 'resultCount' => count($mods), 'totalCount' => 12_345]]),
            '/v1/mods' => Http::response(['data' => array_values(array_intersect_key($mods, array_flip($request['modIds'])))]),
            '/v1/mods/files' => Http::response(['data' => array_values(array_intersect_key($this->cfFiles, array_flip($request['fileIds'])))]),
            '/v1/fingerprints/432' => Http::response(['data' => ['exactMatches' => array_values(array_map(
                fn (array $file): array => ['id' => $file['modId'], 'file' => $file, 'latestFiles' => []],
                array_filter($this->cfFiles, fn (array $file): bool => in_array($file['fileFingerprint'], $request['fingerprints'], true)),
            ))]]),
        };
    }

    private function answer(Request $request): mixed
    {
        $url = parse_url($request->url());
        parse_str($url['query'] ?? '', $query);

        if ($url['host'] === 'api.modrinth.com') {
            $this->modrinthRequests[] = $request;
            if ($this->modrinthDown) {
                return Http::response('', 503);
            }

            return $this->modrinth($url['path'], $request, $query);
        }

        if ($url['host'] === 'api.curseforge.com') {
            $this->cfRequests[] = $request;

            return $this->curseforge($url['path'], $request, $query);
        }

        if ($url['host'] === 'api.mojang.com') {
            $name = basename($url['path']);

            return isset($this->accounts[$name]) ? Http::response(['id' => $this->accounts[$name], 'name' => $name]) : Http::response(['errorMessage' => 'not found'], 404);
        }

        if (in_array($url['host'], ['cdn.modrinth.com', 'mediafilez.forgecdn.net'], true)) {
            $contents = $this->downloads[$request->url()] ?? null;
            if ($contents !== null && preg_match('/^bytes=(\d+)-(\d+)$/D', $request->header('Range')[0] ?? '', $range) === 1) {
                return Http::response(substr($contents, (int) $range[1], $range[2] - $range[1] + 1), 206);
            }

            return Http::response($contents ?? '', $contents === null ? 404 : 200);
        }

        if ($this->wingsDown) {
            return Http::failedConnection();
        }

        // Wings answers 500, not 404, for files and folders that do not exist.
        $missing = Http::response(['error' => 'An unexpected error was encountered while processing this request'], 500);

        if (str_ends_with($url['path'], '/files/list-directory')) {
            $directory = trim($query['directory'], '/');
            $entries = $this->entries($directory);

            return ($entries === [] && $directory !== '') || $directory === $this->listingBroken ? $missing : Http::response($entries);
        }

        if (str_ends_with($url['path'], '/files/contents')) {
            $path = ltrim($query['file'], '/');
            $this->reads[] = $path;

            return isset($this->files[$path])
                ? Http::response($this->files[$path], 200, ['Content-Length' => (string) strlen($this->files[$path])])
                : $missing;
        }

        if ($request->method() === 'GET' && preg_match('#/api/servers/[^/]+$#', $url['path']) === 1) {
            return Http::response($this->state);
        }

        if (str_ends_with($url['path'], '/backup')) {
            $this->backups[] = $request['uuid'];
            Pterodactyl\Models\Backup::query()->where('uuid', $request['uuid'])->update(['completed_at' => now(), 'is_successful' => $this->backupsWork]);

            return Http::response('', 202);
        }

        if (str_ends_with($url['path'], '/commands')) {
            if ($this->state['state'] === 'offline') {
                return Http::response(['error' => 'Cannot send commands to a stopped server instance.'], 502);
            }

            foreach ($request['commands'] as $command) {
                $this->commands[] = $command;
                if ($this->onCommand instanceof Closure) {
                    ($this->onCommand)($command);
                }
            }

            return Http::response('', 204);
        }

        return $this->change(basename($url['path']), $request, $query, $missing)
            ?? throw new RuntimeException('Unexpected request: '.$request->url());
    }

    /** @param array<string, string> $query */
    private function change(string $operation, Request $request, array $query, mixed $error): mixed
    {
        if (($this->failing[$operation] ?? 0) > 0) {
            $this->failing[$operation]--;

            return $error;
        }

        $path = fn (string $name): string => ltrim(trim($request['root'] ?? '', '/').'/'.$name, '/');
        switch ($operation) {
            case 'pull':
                if ($this->pullDisabled) {
                    return Http::response(['error' => 'This functionality is not currently enabled on this instance.'], 400);
                }

                if ($this->pullsRefused > 0) {
                    $this->pullsRefused--;

                    return Http::response(['error' => 'This server has reached its limit of 3 simultaneous remote file downloads at once.'], 400);
                }

                $this->changes[] = "pull {$path($request['file_name'])}";
                if (isset($this->downloads[$request['url']])) {
                    $this->put($path($request['file_name']), substr($this->downloads[$request['url']], 0, $this->pulledBytes));
                }

                $answer = Http::response(['identifier' => 'x'], 202);
                break;
            case 'write':
                $this->changes[] = 'write '.ltrim($query['file'], '/');
                $this->put(ltrim($query['file'], '/'), $request->body());
                $answer = Http::response('', 204);
                break;
            case 'rename':
                foreach ($request['files'] as ['from' => $from, 'to' => $to]) {
                    if (isset($this->files[$path($to)])) {
                        return Http::response(['error' => 'Cannot move or rename file, destination already exists.'], 400);
                    }

                    // Wings reports success for a file that is not there.
                    if (isset($this->files[$path($from)])) {
                        $this->changes[] = "rename {$path($from)} {$path($to)}";
                        $this->put($path($to), $this->files[$path($from)], $this->modified[$path($from)]);
                        $this->locked = array_diff_key($this->locked, [$path($to) => true]) + (isset($this->locked[$path($from)]) ? [$path($to) => true] : []);
                        unset($this->files[$path($from)], $this->locked[$path($from)]);
                    }
                }

                $answer = Http::response('', 204);
                break;
            case 'delete':
                foreach ($request['files'] as $name) {
                    $this->changes[] = "delete {$path($name)}";
                    $this->files = array_filter($this->files, fn (string $file): bool => $file !== $path($name) && ! str_starts_with($file, $path($name).'/'), ARRAY_FILTER_USE_KEY);
                }

                $this->locked = array_intersect_key($this->locked, $this->files);

                $answer = Http::response('', 204);
                break;
            case 'chmod':
                foreach ($request['files'] as ['file' => $file, 'mode' => $mode]) {
                    $this->changes[] = "chmod {$mode} {$path($file)}";
                    unset($this->locked[$path($file)]);
                }

                $answer = Http::response('', 204);
                break;
            case 'decompress':
                $this->changes[] = "decompress {$path($request['file'])}";
                $archive = tempnam(sys_get_temp_dir(), 'pack');
                file_put_contents($archive, $this->files[$path($request['file'])]);
                $zip = new ZipArchive;
                $zip->open($archive);
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $this->put($path($zip->getNameIndex($i)), $zip->getFromIndex($i));
                    $this->locked[$path($zip->getNameIndex($i))] = true;
                }

                $zip->close();
                unlink($archive);
                $answer = Http::response('', 204);
                break;
            default:
                return null;
        }

        // One request can make several changes.
        if ($this->loseAnswerTo !== null && count($this->changes) >= $this->loseAnswerTo) {
            $this->loseAnswerTo = null;
            $this->wingsDown = true;

            return Http::failedConnection();
        }

        if ($this->afterChange instanceof Closure) {
            ($this->afterChange)(end($this->changes) ?: '');
        }

        return $answer;
    }

    /** @param array<string, string> $query */
    private function modrinth(string $path, Request $request, array $query): mixed
    {
        $versions = array_values($this->versions);
        $list = fn (string $name): array => json_decode($query[$name], true, flags: JSON_THROW_ON_ERROR);
        $matches = fn (array $version, array $loaders, array $minecraft): bool => array_intersect($version['loaders'], $loaders) !== [] && array_intersect($version['game_versions'], $minecraft) !== [];

        if ($path === '/v2/version_files/update') {
            $latest = [];
            foreach ($request['hashes'] as $hash) {
                $found = array_filter($versions, fn (array $version): bool => $version['project_id'] === ($this->versions[$hash]['project_id'] ?? null)
                    && $matches($version, $request['loaders'], $request['game_versions'])
                    && in_array($version['version_type'], $request['version_types'], true));
                usort($found, fn (array $a, array $b): int => $b['date_published'] <=> $a['date_published']);
                if ($found !== []) {
                    $latest[$hash] = $found[0];
                }
            }

            return Http::response(json_encode((object) $latest));
        }

        if (preg_match('#^/v2/project/([^/]+)/version$#', $path, $match) === 1) {
            return isset($this->projects[$match[1]])
                ? Http::response(array_values(array_filter($versions, fn (array $version): bool => $version['project_id'] === $match[1] && $matches($version, $list('loaders'), isset($query['game_versions']) ? $list('game_versions') : $version['game_versions']))))
                : Http::response(['error' => 'not_found'], 404);
        }

        return match ($path) {
            '/v2/version_files' => Http::response(json_encode((object) array_intersect_key($this->versions, array_flip($request['hashes'])))),
            '/v2/projects' => Http::response(array_values(array_intersect_key($this->projects, array_flip($list('ids'))))),
            '/v2/versions' => Http::response(array_values(array_filter($versions, fn (array $version): bool => in_array($version['id'], $list('ids'), true)))),
            '/v2/search' => Http::response($this->search),
        };
    }

    /** @return array<string, string> everything in these folders, by path */
    public function in(string ...$folders): array
    {
        $files = array_filter($this->files, fn (string $path): bool => in_array(strstr($path, '/', true) ?: '', $folders, true), ARRAY_FILTER_USE_KEY);
        ksort($files);

        return $files;
    }

    /** @return list<array<string, mixed>> */
    private function entries(string $directory): array
    {
        $prefix = $directory === '' ? '' : $directory.'/';
        $entries = [];
        foreach ($this->files as $path => $contents) {
            if (! str_starts_with($path, $prefix)) {
                continue;
            }

            [$name, $below] = [...explode('/', substr($path, strlen($prefix)), 2), null];
            $entries[$name] = ['name' => $name, 'size' => $below === null ? strlen($contents) : 4096, 'file' => $below === null, 'symlink' => false, 'mime' => $below === null ? 'application/jar' : 'inode/directory', 'created' => $this->modified[$path], 'modified' => $this->modified[$path], 'mode' => '-rw-r--r--', 'mode_bits' => '644'];
        }

        return array_values($entries);
    }
}
