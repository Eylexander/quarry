<?php

declare(strict_types=1);

namespace Quarry\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Server;
use Quarry\Content\ChangeLock;
use Quarry\Content\Inventory;
use Quarry\Content\Resolver;
use Quarry\Content\SameMod;
use Quarry\Jobs\ApplyChange;
use Quarry\Models\Change;
use Quarry\Modpacks\PackInstaller;
use Quarry\Platform\Platform;
use Quarry\Platform\PlatformDetector;
use Quarry\Sources\Catalog;
use Quarry\Sources\Version;
use Quarry\Text;

final readonly class ChangeController
{
    private const string ID = 'regex:/^[A-Za-z0-9_-]{1,64}$/D';

    public function __construct(private PlatformDetector $detector, private Inventory $inventory, private Catalog $catalog, private ChangeLock $lock, private PackInstaller $packs) {}

    /** What installing a project, or these exact versions, would do. Changes nothing. */
    public function plan(Request $request, Server $server): JsonResponse
    {
        abort_unless($request->user()->can('ext.quarry.content', $server), 403);
        $input = $request->validate([
            'project' => ['required_without:versions', 'string', self::ID],
            'versions' => ['required_without:project', 'array', 'between:1,1000'],
            'versions.*' => ['string', 'distinct', self::ID],
        ]);
        $platform = $this->detector->known($server);
        $files = $this->inventory->identified($server, $platform->software);
        $requested = isset($input['versions'])
            ? $this->versions($input['versions'], $platform)
            : [$this->best($input['project'], $platform)];

        return new JsonResponse((new Resolver($this->catalog, $platform, $files))->plan($requested));
    }

    /** Starts installing exactly these versions, in this order, after turning on these files. */
    public function apply(Request $request, Server $server): JsonResponse
    {
        abort_unless($request->user()->can('ext.quarry.content', $server), 403);
        $input = $request->validate([
            'versions' => ['required_without:enable', 'array', 'max:1000'],
            'versions.*' => ['string', 'distinct', self::ID],
            'enable' => ['array', 'max:1000'],
            'enable.*' => ['string', 'distinct'],
        ]);
        $platform = $this->detector->known($server);
        $files = $this->inventory->identified($server, $platform->software);
        $steps = [];
        foreach ($input['enable'] ?? [] as $path) {
            $file = $files->firstWhere('path', $path);
            abort_if($file === null || $file->isEnabled(), 422, Text::get('errors.enable_gone'));
            $steps[] = ['title' => $file->title ?? $file->name(), 'enable' => basename($path)];
        }

        $versions = $this->versions($input['versions'] ?? [], $platform);
        $projects = $this->catalog->projects(array_map(fn (Version $version): string => $version->projectId, $versions));
        foreach ($versions as $version) {
            $project = $projects[$version->projectId] ?? null;
            $steps[] = [
                'title' => $project['title'] ?? $version->file['name'],
                'icon' => $project['icon'] ?? null,
                'version' => $version->toArray(),
                'twin' => $files->contains('project_id', $version->projectId) ? null : SameMod::find($files, $version->projectId, $project['title'] ?? null, $version->file['name'])?->project_id,
            ];
        }

        $change = $this->lock->forRequest($server, fn (): Change => Change::begin($server, $request->user()->id, $steps));
        ApplyChange::dispatch($server->uuid);

        return new JsonResponse($change->payload(), 202);
    }

    /** Goes on with a change that failed, from the step at which it did. */
    public function retry(Request $request, Server $server): JsonResponse
    {
        abort_unless($request->user()->can('ext.quarry.content', $server), 403);
        $change = $this->lock->forRequest($server, function () use ($request, $server): Change {
            $change = Change::query()->whereKey($server->uuid)->where('status', Change::FAILED)->first() ?? abort(404, Text::get('errors.nothing_to_retry'));
            // A backup that was made is still good.
            $change->update(['status' => Change::RUNNING, 'user_id' => $request->user()->id, 'phase' => 'start', 'error' => null, 'state' => array_intersect_key($change->state, ['backup' => true])]);

            return $change;
        });
        ApplyChange::dispatch($server->uuid);

        return new JsonResponse($change->payload(), 202);
    }

    /** Forgets the outcome of the last change. */
    public function dismiss(Request $request, Server $server): Response
    {
        abort_unless($request->user()->can('ext.quarry.content', $server), 403);
        $this->lock->forRequest($server, function () use ($server): void {
            $change = Change::query()->find($server->uuid);
            if ($change?->status === Change::FAILED && isset($change->steps[$change->position]['pack'])) {
                try {
                    $this->packs->discard($server);
                } catch (DaemonConnectionException) {
                    // The node is away. The next modpack clears the folder as well.
                }
            }

            $change?->delete();
        });

        return response()->noContent();
    }

    private function best(string $project, Platform $platform): Version
    {
        $versions = $this->catalog->versionsOf($project, $platform);
        abort_if($versions === null, 404);
        $best = Resolver::pick($versions, $platform) ?? abort(422, Text::get('errors.no_version', ['server' => $platform->software->label().' '.$platform->minecraft]));
        abort_if($best->file === null, 422, Text::get('errors.blocked'));

        return $best;
    }

    /**
     * @param  list<string>  $ids
     * @return list<Version>
     */
    private function versions(array $ids, Platform $platform): array
    {
        $found = $this->catalog->versions($ids);
        $versions = [];
        foreach ($ids as $id) {
            $version = $found[$id] ?? null;
            abort_unless($version?->runsOn($platform) === true, 422, Text::get('errors.version_gone'));
            abort_if(isset($versions[$version->projectId]), 422, Text::get('errors.one_version_each'));
            $versions[$version->projectId] = $version;
        }

        return array_values($versions);
    }
}
