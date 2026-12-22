<?php

declare(strict_types=1);

namespace Quarry\Http\Controllers;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Pterodactyl\Models\Server;
use Quarry\Content\ChangeLock;
use Quarry\Content\Inventory;
use Quarry\Jobs\ApplyChange;
use Quarry\Models\Change;
use Quarry\Models\ServerPack;
use Quarry\Modpacks\Pack;
use Quarry\Modpacks\PackPlanner;
use Quarry\Modpacks\PackReader;
use Quarry\Modpacks\PackVersion;
use Quarry\Platform\Platform;
use Quarry\Platform\PlatformDetector;
use Quarry\Sources\ModrinthSource;
use Quarry\Text;
use Quarry\Wings\Console;

final readonly class PackController
{
    private const string ID = 'regex:/^[A-Za-z0-9_-]{1,64}$/D';

    public function __construct(
        private PlatformDetector $detector,
        private ModrinthSource $source,
        private PackReader $reader,
        private PackPlanner $planner,
        private Inventory $inventory,
        private Console $console,
        private ChangeLock $lock,
    ) {}

    public function search(Request $request, Server $server): JsonResponse
    {
        $platform = $this->platform($request, $server);
        $input = $request->validate([
            'query' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(ModrinthSource::SORTS)],
            'page' => ['nullable', 'integer', 'between:1,500'],
            'all' => ['nullable', 'boolean'],
        ]);
        $page = (int) ($input['page'] ?? 1);

        return new JsonResponse([
            ...$this->source->searchPacks($platform->software, $request->boolean('all') ? null : $platform->minecraft, trim($input['query'] ?? ''), $input['sort'] ?? 'relevance', $page),
            'page' => $page,
            'per_page' => ModrinthSource::PER_PAGE,
        ]);
    }

    public function versions(Request $request, Server $server, string $project): JsonResponse
    {
        $platform = $this->platform($request, $server);
        $versions = $this->source->packVersions($project, $platform->software) ?? abort(404);

        return new JsonResponse(array_map(fn (PackVersion $version): array => [
            'id' => $version->id,
            'version' => $version->number,
            'channel' => $version->channel,
            'published' => $version->published,
            'minecraft' => $version->minecraft,
            'fits' => in_array($platform->minecraft, $version->minecraft, true),
        ], $versions));
    }

    /** What installing this version would do. Changes nothing. */
    public function plan(Request $request, Server $server): JsonResponse
    {
        $platform = $this->platform($request, $server);
        $input = $request->validate($this->rules());
        $version = $this->version($input['version']);
        $pack = $this->reader->read($version);
        $mismatch = $this->mismatch($server, $platform, $pack);
        if ($mismatch !== null) {
            return new JsonResponse(['mismatch' => $mismatch]);
        }

        $loader = $this->detector->loader($server);

        return new JsonResponse([
            'mismatch' => null,
            ...$this->planned($server, $platform, $version, $pack, $input)['view'],
            'old_loader' => $loader !== null && version_compare($loader, $pack->loaderVersion, '<') ? ['installed' => $loader, 'wanted' => $pack->loaderVersion] : null,
            'stopped' => $this->console->state($server) === 'offline',
            'backup' => $this->canBackUp($request, $server),
        ]);
    }

    public function apply(Request $request, Server $server): JsonResponse
    {
        $platform = $this->platform($request, $server);
        $input = $request->validate([...$this->rules(), 'fingerprint' => ['required', 'string'], 'without_backup' => ['required', 'boolean']]);
        $this->mustBeReady($request, $server);

        $version = $this->version($input['version']);
        $pack = $this->reader->read($version);
        abort_if($this->mismatch($server, $platform, $pack) !== null, 422, Text::get('errors.pack_mismatch'));

        return $this->begin($request, $server, fn (): array => $this->planned($server, $platform, $version, $pack, $input), false);
    }

    /** What removing the installed pack would do. Changes nothing. */
    public function planRemoval(Request $request, Server $server): JsonResponse
    {
        $platform = $this->platform($request, $server);

        return new JsonResponse([
            ...$this->plannedRemoval($server, $platform)['view'],
            'stopped' => $this->console->state($server) === 'offline',
            'backup' => $this->canBackUp($request, $server),
        ]);
    }

    public function remove(Request $request, Server $server): JsonResponse
    {
        $platform = $this->platform($request, $server);
        $request->validate(['fingerprint' => ['required', 'string'], 'without_backup' => ['required', 'boolean']]);
        $this->mustBeReady($request, $server);

        return $this->begin($request, $server, fn (): array => $this->plannedRemoval($server, $platform), true);
    }

    private function mustBeReady(Request $request, Server $server): void
    {
        abort_unless($this->console->state($server) === 'offline', 409, Text::get('errors.pack_running'));
        abort_unless($this->canBackUp($request, $server) || $request->boolean('without_backup'), 422, Text::get('errors.pack_no_backup'));
    }

    /** @param Closure(): array{view: array<string, mixed>, work: array<string, mixed>} $plan */
    private function begin(Request $request, Server $server, Closure $plan, bool $removes): JsonResponse
    {
        $change = $this->lock->forRequest($server, function () use ($request, $server, $plan, $removes): Change {
            ['view' => $view, 'work' => $work] = $plan();
            abort_unless(hash_equals($view['fingerprint'], $request->string('fingerprint')->toString()), 409, Text::get('errors.pack_changed'));
            ServerPack::query()->updateOrCreate(['server_uuid' => $server->uuid], ['plan' => $work]);

            return Change::begin($server, $request->user()->id, [[
                'title' => "{$view['project']['title']} {$view['version']}",
                'icon' => $view['project']['icon'],
                'pack' => [
                    'backup' => ! $request->boolean('without_backup'),
                    'removes' => $removes,
                    'files' => count($work['downloads']) + ($work['archive'] === null ? 0 : 1),
                    'size' => $view['download_size'],
                ],
            ]]);
        });
        ApplyChange::dispatch($server->uuid);

        return new JsonResponse($change->payload(), 202);
    }

    /** @return array<string, list<mixed>> */
    private function rules(): array
    {
        return ['version' => ['required', 'string', self::ID], 'choices' => ['nullable', 'array', 'max:2000'], 'choices.*' => ['string', 'max:1000'], 'keep' => ['nullable', 'array', 'max:2000'], 'keep.*' => ['string', 'max:1000']];
    }

    private function platform(Request $request, Server $server): Platform
    {
        abort_unless($request->user()->can('ext.quarry.content', $server), 403);
        $platform = $this->detector->known($server);
        abort_unless($platform->software->folder() === 'mods', 409, Text::get('errors.pack_software'));

        return $platform;
    }

    private function version(string $id): PackVersion
    {
        return $this->source->packVersion($id) ?? abort(422, Text::get('errors.pack_not_for_servers'));
    }

    /**
     * @param  array{choices?: list<string>|null, keep?: list<string>|null}  $input
     * @return array{view: array<string, mixed>, work: array<string, mixed>}
     */
    private function planned(Server $server, Platform $platform, PackVersion $version, Pack $pack, array $input): array
    {
        return $this->planner->plan($server, $platform, $version, $pack, $this->inventory->identified($server, $platform->software), $input['choices'] ?? null, $input['keep'] ?? null);
    }

    /** @return array{view: array<string, mixed>, work: array<string, mixed>} */
    private function plannedRemoval(Server $server, Platform $platform): array
    {
        $pack = ServerPack::query()->whereNotNull('project_id')->find($server->uuid) ?? abort(409, Text::get('errors.pack_none'));

        return $this->planner->planRemoval($server, $pack, $this->inventory->identified($server, $platform->software));
    }

    /** @return array<string, mixed>|null what the server would have to run instead */
    private function mismatch(Server $server, Platform $platform, Pack $pack): ?array
    {
        return $pack->minecraft === $platform->minecraft && in_array($pack->loader, $platform->software->loaders(), true) ? null : [
            'minecraft' => $pack->minecraft,
            'loader' => $pack->loader,
            'loader_version' => $pack->loaderVersion,
            'supported' => in_array($pack->loader, ['fabric', 'quilt'], true),
            'variables' => $this->detector->variablesFor($server, $pack->minecraft, $pack->loaderVersion),
        ];
    }

    private function canBackUp(Request $request, Server $server): bool
    {
        return $request->user()->can('backup.create', $server) && $server->backups()->nonFailed()->count() < $server->backup_limit;
    }
}
