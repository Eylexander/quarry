<?php

declare(strict_types=1);

namespace Quarry\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Pterodactyl\Models\Server;
use Quarry\Content\Inventory;
use Quarry\Content\Scanner;
use Quarry\Jobs\ScanContent;
use Quarry\Models\ContentFile;
use Quarry\Platform\PlatformDetector;
use Quarry\Platform\Software;

final readonly class ContentController
{
    public function __construct(private PlatformDetector $detector, private Inventory $inventory, private Scanner $scanner) {}

    public function index(Request $request, Server $server): JsonResponse
    {
        abort_unless($request->user()->can('ext.quarry.view', $server), 403);
        $platform = $this->detector->detect($server);
        abort_unless($platform->software instanceof Software, 409, 'Quarry does not support the software this server runs.');

        $files = $this->inventory->sync($server, $platform->software);
        $remaining = $files->whereIn('status', [ContentFile::PENDING, ContentFile::HASHED])->count();
        $error = $this->scanner->error($server);
        if ($remaining > 0 && $error === null) {
            ScanContent::dispatch($server->uuid);
        }

        return new JsonResponse([
            'platform' => $platform->payload(),
            'items' => $files->map(fn (ContentFile $file): array => $file->payload())->all(),
            'scan' => ['remaining' => $remaining, 'error' => $error],
        ]);
    }

    /** Tries again what failed before. */
    public function scan(Request $request, Server $server): Response
    {
        abort_unless($request->user()->can('ext.quarry.view', $server), 403);
        $this->scanner->retry($server);
        ScanContent::dispatch($server->uuid);

        return response()->noContent();
    }
}
