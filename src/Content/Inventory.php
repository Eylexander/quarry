<?php

declare(strict_types=1);

namespace Quarry\Content;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Pterodactyl\Contracts\Files\ListsDirectories;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Server;
use Quarry\Models\ContentFile;
use Quarry\Platform\Software;

/** Keeps the stored list of jars in step with the folder on the server, which is always right. */
final readonly class Inventory
{
    public function __construct(private ListsDirectories $directories) {}

    /** @return Collection<int, ContentFile> */
    public function sync(Server $server, Software $software): Collection
    {
        $onDisk = $this->jars($server, $software->folder());
        $stored = ContentFile::query()->where('server_uuid', $server->uuid)->get()->keyBy('path_hash');
        $gone = $stored->diffKeys($onDisk);

        foreach ($onDisk as $hash => $jar) {
            $file = $stored->get($hash);
            if ($file?->size === $jar['size'] && $file->modified === $jar['modified']) {
                continue;
            }

            // Turning a jar off and on renames it, which changes neither its size nor its date.
            $renamed = $file === null ? $gone->first(fn (ContentFile $old): bool => $old->size === $jar['size']
                && $old->modified === $jar['modified']
                && $old->name() === basename($jar['path'], ContentFile::DISABLED_SUFFIX)) : null;
            if ($renamed instanceof ContentFile) {
                $renamed->update(['path' => $jar['path'], 'path_hash' => $hash]);
                $gone->forget($gone->search($renamed, true));

                continue;
            }

            // Two requests can find the same new jar at once.
            ContentFile::query()->updateOrCreate(['server_uuid' => $server->uuid, 'path_hash' => $hash], [
                ...$jar,
                'status' => ContentFile::PENDING,
                'sha512' => null, 'source' => null, 'project_id' => null, 'version_id' => null,
                'title' => null, 'version' => null, 'icon_url' => null,
            ]);
        }

        ContentFile::query()->whereKey($gone->modelKeys())->delete();

        return ContentFile::query()->where('server_uuid', $server->uuid)->get()
            ->sortBy(fn (ContentFile $file): string => Str::lower($file->title ?? $file->name()), SORT_NATURAL)
            ->values();
    }

    public function forget(string $serverUuid): void
    {
        ContentFile::query()->where('server_uuid', $serverUuid)->delete();
    }

    /** @return array<string, array{path: string, size: int, modified: string}> by path hash */
    private function jars(Server $server, string $folder): array
    {
        try {
            $entries = $this->directories->list($server, '/'.$folder);
        } catch (DaemonConnectionException $exception) {
            // A server that never started has no folder yet.
            throw_unless($exception->getStatusCode() === 404, $exception);

            return [];
        }

        $jars = [];
        foreach ($entries as $entry) {
            $name = $entry['name'] ?? '';
            if (($entry['file'] ?? false) && preg_match('/\.jar(?:\.disabled)?$/D', $name) === 1) {
                $path = $folder.'/'.$name;
                $jars[sha1($path)] = ['path' => $path, 'size' => $entry['size'] ?? 0, 'modified' => $entry['modified'] ?? ''];
            }
        }

        return $jars;
    }
}
