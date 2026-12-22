<?php

declare(strict_types=1);

namespace Quarry\Content;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Pterodactyl\Models\Server;
use Quarry\Jobs\ScanContent;
use Quarry\Models\ContentFile;
use Quarry\Platform\Software;
use Quarry\Sources\CurseForgeSource;
use Quarry\Text;
use Quarry\Wings\ServerFolder;

/** Keeps the stored list of jars in step with the folder on the server, which is always right. */
final readonly class Inventory
{
    public function __construct(private ServerFolder $folder, private CurseForgeSource $curseforge) {}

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
                'title' => null, 'version' => null, 'icon_url' => null, 'details' => null,
            ]);
        }

        ContentFile::query()->whereKey($gone->modelKeys())->delete();
        if ($this->curseforge->isEnabled()) {
            // From before there was a key.
            ContentFile::query()->where('server_uuid', $server->uuid)->where('status', ContentFile::UNKNOWN)->whereNull('source')->update(['status' => ContentFile::UNLISTED]);
        }

        return ContentFile::query()->where('server_uuid', $server->uuid)->get()
            ->sortBy(fn (ContentFile $file): string => Str::lower($file->title ?? $file->name()), SORT_NATURAL)
            ->values();
    }

    /** @return Collection<int, ContentFile> once Modrinth was asked about each of them. CurseForge may be away for longer. */
    public function identified(Server $server, Software $software): Collection
    {
        $files = $this->sync($server, $software);
        if ($files->contains(fn (ContentFile $file): bool => $file->isWaiting() && $file->status !== ContentFile::UNLISTED)) {
            ScanContent::dispatch($server->uuid);
            abort(409, Text::get('errors.identifying'));
        }

        return $files;
    }

    public function forget(string $serverUuid): void
    {
        ContentFile::query()->where('server_uuid', $serverUuid)->delete();
    }

    /** @return array<string, array{path: string, size: int, modified: string}> by path hash */
    private function jars(Server $server, string $folder): array
    {
        $jars = [];
        foreach ($this->folder->files($server, $folder) as $name => $file) {
            if (preg_match('/\.jar(?:\.disabled)?$/D', (string) $name) === 1) {
                $path = $folder.'/'.$name;
                $jars[sha1($path)] = ['path' => $path, ...$file];
            }
        }

        return $jars;
    }
}
