<?php

declare(strict_types=1);

namespace Quarry\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Pterodactyl\Contracts\Files\DeletesFiles;
use Pterodactyl\Contracts\Files\RenamesFiles;
use Pterodactyl\Models\Server;
use Quarry\Content\ChangeLock;
use Quarry\Content\ConfigFinder;
use Quarry\Content\Inventory;
use Quarry\Models\ContentFile;
use Quarry\Models\ServerRecord;
use Quarry\Platform\PlatformDetector;
use Quarry\Platform\Software;
use Quarry\Text;

/** Changes to one installed file. Paths are only ever compared with those of listed files. */
final readonly class FileController
{
    public function __construct(
        private PlatformDetector $detector,
        private Inventory $inventory,
        private ChangeLock $lock,
        private RenamesFiles $renames,
        private DeletesFiles $deletes,
    ) {}

    public function toggle(Request $request, Server $server): Response
    {
        abort_unless($request->user()->can('ext.quarry.content', $server), 403);
        $input = $request->validate(['path' => ['required', 'string'], 'enabled' => ['required', 'boolean']]);
        $software = $this->detector->supported($server)->software;

        return $this->lock->forRequest($server, function () use ($server, $software, $input): Response {
            $file = $this->find($server, $software, $input['path']);
            if ($file->isEnabled() === (bool) $input['enabled']) {
                return response()->noContent();
            }

            $target = $file->name().($input['enabled'] ? '' : ContentFile::DISABLED_SUFFIX);
            $path = $software->folder().'/'.$target;
            abort_if($this->exists($server, $path), 409, Text::get('errors.name_taken', ['name' => $target]));

            $this->renames->rename($server, '/'.$software->folder(), [['from' => basename($file->path), 'to' => $target]]);

            return $this->confirm($server, $software, fn (): bool => $this->exists($server, $path));
        });
    }

    public function remove(Request $request, Server $server): Response
    {
        abort_unless($request->user()->can('ext.quarry.content', $server), 403);
        $input = $request->validate(['path' => ['required', 'string']]);
        $software = $this->detector->supported($server)->software;

        return $this->lock->forRequest($server, function () use ($server, $software, $input): Response {
            $file = $this->find($server, $software, $input['path']);
            $this->deletes->delete($server, '/'.$software->folder(), [basename($file->path)]);

            return $this->confirm($server, $software, fn (): bool => ! $this->exists($server, $file->path));
        });
    }

    /** Where the settings of a mod or plugin are, for a link to them. */
    public function config(Request $request, Server $server, ConfigFinder $finder): JsonResponse
    {
        abort_unless($request->user()->can('ext.quarry.view', $server) && $request->user()->can('file.read', $server), 403);
        $input = $request->validate(['path' => ['required', 'string']]);
        $software = $this->detector->supported($server)->software;

        return new JsonResponse($finder->find($server, $software, $this->find($server, $software, $input['path'])));
    }

    /** The browser sends files straight to the node, so it has to say when it did. */
    public function uploaded(Request $request, Server $server): Response
    {
        abort_unless($request->user()->can('ext.quarry.content', $server), 403);
        ServerRecord::markChanged($server);

        return response()->noContent();
    }

    private function find(Server $server, Software $software, string $path): ContentFile
    {
        return $this->inventory->sync($server, $software)->firstWhere('path', $path) ?? abort(404, Text::get('errors.file_gone'));
    }

    private function exists(Server $server, string $path): bool
    {
        return ContentFile::query()->where('server_uuid', $server->uuid)->where('path_hash', sha1($path))->exists();
    }

    /**
     * Wings reports success for some things it did not do, so look at the folder again.
     *
     * @param  callable(): bool  $worked
     */
    private function confirm(Server $server, Software $software, callable $worked): Response
    {
        $this->inventory->sync($server, $software);
        abort_unless($worked(), 502, Text::get('errors.not_changed'));
        ServerRecord::markChanged($server);

        return response()->noContent();
    }
}
