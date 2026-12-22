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

    public bool $wingsDown = false;

    public bool $modrinthDown = false;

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
        $this->versions[hash('sha512', $contents)] = ['id' => 'v-'.$projectId, 'project_id' => $projectId, 'version_number' => $version];
        $this->projects[$projectId] = ['id' => $projectId, 'slug' => strtolower($title), 'title' => $title, 'icon_url' => "https://cdn.modrinth.com/data/{$projectId}/icon.png"];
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

            return match ($url['path']) {
                '/v2/version_files' => Http::response(json_encode((object) array_intersect_key($this->versions, array_flip($request['hashes'])))),
                '/v2/projects' => Http::response(array_values(array_intersect_key($this->projects, array_flip(json_decode($query['ids'], true))))),
            };
        }

        if ($this->wingsDown) {
            return Http::failedConnection();
        }

        if (str_ends_with($url['path'], '/files/list-directory')) {
            $directory = trim($query['directory'], '/').'/';
            $entries = [];
            foreach ($this->files as $path => $contents) {
                if (str_starts_with($path, $directory) && ! str_contains(substr($path, strlen($directory)), '/')) {
                    $entries[] = ['name' => basename($path), 'size' => strlen($contents), 'file' => true, 'symlink' => false, 'mime' => 'application/jar', 'created' => $this->modified[$path], 'modified' => $this->modified[$path], 'mode' => '-rw-r--r--', 'mode_bits' => '644'];
                }
            }

            return Http::response($entries, $entries === [] ? 404 : 200);
        }

        if (str_ends_with($url['path'], '/files/contents')) {
            $path = ltrim($query['file'], '/');
            $this->reads[] = $path;

            return isset($this->files[$path])
                ? Http::response($this->files[$path], 200, ['Content-Length' => (string) strlen($this->files[$path])])
                : Http::response(['error' => 'The requested resource was not found on the system.'], 404);
        }

        throw new RuntimeException('Unexpected request: '.$request->url());
    }
}
