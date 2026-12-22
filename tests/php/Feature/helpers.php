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

/** Loads Quarry through the panel's own extension loader, as an installed extension is. */
function loadQuarry(): void
{
    expect(Schema::hasTable('quarry_files'))->toBeTrue('Run dev/test.sh, which migrates the test database.');

    config(['extensions.enabled' => true, 'extensions.directory' => getenv('QUARRY_DIR')]);
    app()->forgetInstance(ExtensionRepository::class);
    app()->forgetInstance(ExtensionProviderLoader::class);
    Extension::query()->create(['identifier' => 'quarry', 'version' => '0.1.0', 'enabled' => true]);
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

    /** @var array<string, int> operation => how many times it still fails, such as ['rename' => 1] */
    public array $failing = [];

    /** @var array<string, mixed> what the node says about the server */
    public array $state = ['state' => 'offline'];

    /** @var list<string> every change made on the node, in order */
    public array $changes = [];

    /** The number of the change that is made but whose answer gets lost, after which the node is away. */
    public ?int $loseAnswerTo = null;

    /** @var (Closure(string): void)|null called after each change on the node */
    public ?Closure $afterChange = null;

    public bool $modrinthDown = false;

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

        if ($url['host'] === 'cdn.modrinth.com') {
            return Http::response($this->downloads[$request->url()] ?? '', isset($this->downloads[$request->url()]) ? 200 : 404);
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
                        unset($this->files[$path($from)]);
                    }
                }

                $answer = Http::response('', 204);
                break;
            case 'delete':
                foreach ($request['files'] as $name) {
                    $this->changes[] = "delete {$path($name)}";
                    unset($this->files[$path($name)]);
                }

                $answer = Http::response('', 204);
                break;
            default:
                return null;
        }

        if (count($this->changes) === $this->loseAnswerTo) {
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
                ? Http::response(array_values(array_filter($versions, fn (array $version): bool => $version['project_id'] === $match[1] && $matches($version, $list('loaders'), $list('game_versions')))))
                : Http::response(['error' => 'not_found'], 404);
        }

        return match ($path) {
            '/v2/version_files' => Http::response(json_encode((object) array_intersect_key($this->versions, array_flip($request['hashes'])))),
            '/v2/projects' => Http::response(array_values(array_intersect_key($this->projects, array_flip($list('ids'))))),
            '/v2/versions' => Http::response(array_values(array_filter($versions, fn (array $version): bool => in_array($version['id'], $list('ids'), true)))),
            '/v2/search' => Http::response($this->search),
        };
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
