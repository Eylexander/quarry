<?php

declare(strict_types=1);

namespace Quarry\Http\Controllers;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Pterodactyl\Models\Server;
use Quarry\Content\Inventory;
use Quarry\Content\RestartCheck;
use Quarry\Content\SameMod;
use Quarry\Content\Scanner;
use Quarry\Content\UpdateChecker;
use Quarry\Jobs\ApplyChange;
use Quarry\Jobs\ScanContent;
use Quarry\Models\Change;
use Quarry\Models\ContentFile;
use Quarry\Models\ServerPack;
use Quarry\Platform\PlatformDetector;
use Quarry\Sources\Catalog;

final readonly class ContentController
{
    public function __construct(private PlatformDetector $detector, private Inventory $inventory, private Scanner $scanner, private RestartCheck $restart, private UpdateChecker $updates, private Catalog $catalog) {}

    public function index(Request $request, Server $server): JsonResponse
    {
        abort_unless($request->user()->can('ext.quarry.view', $server), 403);
        $platform = $this->detector->supported($server);
        $change = Change::query()->find($server->uuid);
        if ($change?->isStale() === true) {
            ApplyChange::dispatch($server->uuid);
        }

        $files = $this->inventory->sync($server, $platform->software);
        $remaining = $files->filter(fn (ContentFile $file): bool => $file->isWaiting())->count();
        $error = $this->scanner->error($server);
        if ($remaining > 0 && $error === null) {
            ScanContent::dispatch($server->uuid);
        }

        if ($error === 'curseforge') {
            // Without CurseForge, everything else still works.
            $remaining = $files->whereIn('status', [ContentFile::PENDING, ContentFile::HASHED])->count();
        }

        $neededBy = $this->neededBy($files);

        return new JsonResponse([
            'platform' => $platform->payload(),
            'sources' => $this->catalog->sources(),
            'items' => $files->map(fn (ContentFile $file): array => $file->payload($neededBy[$file->project_id] ?? []))->all(),
            'scan' => ['remaining' => $remaining, 'error' => $error],
            'change' => $change?->payload(),
            'pack' => ServerPack::payloadOf($server->uuid),
            'restart' => $this->restart->isNeeded($server),
        ]);
    }

    public function updates(Request $request, Server $server): JsonResponse
    {
        abort_unless($request->user()->can('ext.quarry.view', $server), 403);
        $platform = $this->detector->known($server);

        return new JsonResponse($this->updates->check($platform, $this->inventory->sync($server, $platform->software)));
    }

    /** Tries again what failed before. */
    public function scan(Request $request, Server $server): Response
    {
        abort_unless($request->user()->can('ext.quarry.view', $server), 403);
        $this->scanner->retry($server);
        ScanContent::dispatch($server->uuid);

        return response()->noContent();
    }

    /**
     * @param  Collection<int, ContentFile>  $files
     * @return array<string, list<string>> project => the titles of what needs it and is turned on
     */
    private function neededBy(Collection $files): array
    {
        $neededBy = [];
        foreach ($files as $file) {
            foreach ($file->isEnabled() ? $file->release()?->dependenciesOf('required') ?? [] : [] as $dependency) {
                $neededBy[SameMod::meeting($files, $dependency)][] = $file->title ?? $file->name();
            }
        }

        return $neededBy;
    }
}
