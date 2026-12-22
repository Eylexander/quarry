<?php

declare(strict_types=1);

namespace Quarry\Http\Controllers;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Pterodactyl\Models\Server;
use Quarry\Content\ChangeLock;
use Quarry\Content\Inventory;
use Quarry\Content\Resolver;
use Quarry\Jobs\ApplyChange;
use Quarry\Models\Change;
use Quarry\Models\ContentFile;
use Quarry\Platform\Platform;
use Quarry\Platform\PlatformDetector;
use Quarry\Sources\ModrinthSource;
use Quarry\Sources\Version;

final readonly class ChangeController
{
    private const string ID = 'regex:/^[A-Za-z0-9_-]{1,64}$/D';

    public function __construct(private PlatformDetector $detector, private Inventory $inventory, private ModrinthSource $source, private ChangeLock $lock) {}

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
        $files = $this->identified($server, $platform);
        $requested = isset($input['versions'])
            ? $this->versions($input['versions'], $platform)
            : [$this->best($input['project'], $platform)];

        return new JsonResponse((new Resolver($this->source, $platform, $files))->plan($requested));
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
        $files = $this->identified($server, $platform);
        $steps = [];
        foreach ($input['enable'] ?? [] as $path) {
            $file = $files->firstWhere('path', $path);
            abort_if($file === null || $file->isEnabled(), 422, 'A file that should be turned on is no longer there.');
            $steps[] = ['title' => $file->title ?? $file->name(), 'enable' => basename($path)];
        }

        $versions = $this->versions($input['versions'] ?? [], $platform);
        $projects = $this->source->projects(array_map(fn (Version $version): string => $version->projectId, $versions));
        foreach ($versions as $version) {
            $project = $projects[$version->projectId] ?? null;
            $steps[] = ['title' => $project['title'] ?? $version->file['name'], 'icon' => $project['icon'] ?? null, 'version' => $version->toArray()];
        }

        $change = $this->lock->forRequest($server, fn (): Change => Change::query()->updateOrCreate(['server_uuid' => $server->uuid], [
            'user_id' => $request->user()->id, 'status' => Change::RUNNING, 'steps' => $steps,
            'position' => 0, 'phase' => 'start', 'state' => [], 'error' => null,
        ]));
        ApplyChange::dispatch($server->uuid);

        return new JsonResponse($change->payload(), 202);
    }

    /** Forgets the outcome of the last change. */
    public function dismiss(Request $request, Server $server): Response
    {
        abort_unless($request->user()->can('ext.quarry.content', $server), 403);
        $this->lock->forRequest($server, fn (): mixed => Change::query()->whereKey($server->uuid)->delete());

        return response()->noContent();
    }

    /** @return Collection<int, ContentFile> */
    private function identified(Server $server, Platform $platform): Collection
    {
        $files = $this->inventory->sync($server, $platform->software);
        abort_if($files->contains(fn (ContentFile $file): bool => $file->isWaiting()), 409, 'Quarry is still identifying the installed files. Try again in a moment.');

        return $files;
    }

    private function best(string $project, Platform $platform): Version
    {
        $versions = $this->source->versionsOf($project, $platform);
        abort_if($versions === null, 404);

        return Resolver::pick($versions, $platform)
            ?? abort(422, "This has no version for {$platform->software->label()} {$platform->minecraft}.");
    }

    /**
     * @param  list<string>  $ids
     * @return list<Version>
     */
    private function versions(array $ids, Platform $platform): array
    {
        $found = $this->source->versions($ids);
        $versions = [];
        foreach ($ids as $id) {
            $version = $found[$id] ?? null;
            abort_unless($version?->runsOn($platform) === true, 422, 'One of these versions no longer exists or does not run on this server.');
            abort_if(isset($versions[$version->projectId]), 422, 'Choose one version of each project.');
            $versions[$version->projectId] = $version;
        }

        return array_values($versions);
    }
}
