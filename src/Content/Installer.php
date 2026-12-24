<?php

declare(strict_types=1);

namespace Quarry\Content;

use Illuminate\Support\Sleep;
use Pterodactyl\Contracts\Files\DeletesFiles;
use Pterodactyl\Contracts\Files\PullsFiles;
use Pterodactyl\Contracts\Files\RenamesFiles;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Server;
use Quarry\Models\Change;
use Quarry\Models\ContentFile;
use Quarry\Models\ServerRecord;
use Quarry\Modpacks\PackInstaller;
use Quarry\Platform\Software;
use Quarry\Sources\Catalog;
use Quarry\Sources\ModrinthSource;
use Quarry\Sources\Version;
use Quarry\Text;
use Quarry\Wings\ServerFiles;
use Quarry\Wings\ServerFolder;
use Throwable;

/**
 * Carries out a change, step by step and phase by phase. Every phase looks at what is there
 * first, so it can be repeated after it was interrupted halfway.
 *
 * Installing downloads next to the jars under a name the server ignores, moves the old jars
 * aside, moves the new one in, and only then deletes the old ones. When something goes wrong
 * before that, the old jars are moved back.
 */
final readonly class Installer
{
    private const string OLD = '.quarry-old';

    /** A download that does not grow for this long has failed. Wings does not report why. */
    private const int STALL_SECONDS = 30;

    public function __construct(
        private ServerFolder $folder,
        private ServerFiles $files,
        private PullsFiles $pulls,
        private RenamesFiles $renames,
        private DeletesFiles $deletes,
        private PackInstaller $packs,
    ) {}

    /**
     * Works on the change until it ends or the time is up.
     *
     * @return bool whether there is more to do now; false as well when the node is away
     */
    public function run(Server $server, Software $software, Change $change, int $seconds): bool
    {
        $deadline = now()->addSeconds($seconds);
        while ($change->isRunning()) {
            if (now() >= $deadline) {
                return true;
            }

            try {
                $this->advance($server, $software->folder(), $change);
            } catch (StepFailed $failure) {
                $this->fail($change, $failure->getMessage(), $software->folder());
            } catch (DaemonConnectionException $exception) {
                // The node is away. What was done so far is saved, so this can go on later.
                if ($exception->getStatusCode() === 504) {
                    return false;
                }

                $this->fail($change, Text::get('errors.node_refused'), $software->folder());
            } catch (Throwable $exception) {
                report($exception);
                $this->fail($change, Text::get('errors.unexpected'), $software->folder());
            }
        }

        return false;
    }

    private function advance(Server $server, string $folder, Change $change): void
    {
        $step = $change->steps[$change->position];
        if (isset($step['enable'])) {
            $this->enable($server, $folder, $change, $step['enable']);

            return;
        }

        if (isset($step['pack'])) {
            if ($this->packs->advance($server, $change)) {
                $this->finish($server, $change);
            }

            return;
        }

        $version = Version::fromModrinth($step['version']);
        match ($change->phase) {
            'start' => $this->start($server, $folder, $change, $version, $step['twin'] ?? null),
            'download' => $this->download($server, $folder, $change, $version),
            'backup' => $this->backup($server, $folder, $change),
            'swap' => $this->swap($server, $folder, $change, $version),
            'clean' => $this->clean($server, $folder, $change, $version, $step),
            'restore' => $this->restore($server, $folder, $change),
        };
    }

    private function enable(Server $server, string $folder, Change $change, string $name): void
    {
        $target = basename($name, ContentFile::DISABLED_SUFFIX);
        $files = $this->folder->files($server, $folder);
        if (isset($files[$name])) {
            throw_if(isset($files[$target]), StepFailed::class, Text::get('errors.name_taken', ['name' => $target]));
            $this->renames->rename($server, '/'.$folder, [['from' => $name, 'to' => $target]]);
            $files = $this->folder->files($server, $folder);
        }

        throw_unless(isset($files[$target]), StepFailed::class, Text::get('errors.named_gone', ['name' => $target]));
        $this->finish($server, $change);
    }

    /** @param string|null $twin the same mod from the other source, which this takes the place of */
    private function start(Server $server, string $folder, Change $change, Version $version, ?string $twin): void
    {
        $file = $version->file ?? throw new StepFailed(Text::get('errors.no_file'));
        $files = $this->folder->files($server, $folder);
        $replaces = ContentFile::query()->where('server_uuid', $server->uuid)->whereIn('project_id', array_filter([$version->projectId, $twin]))->get()
            ->filter(fn (ContentFile $old): bool => isset($files[basename($old->path)]));
        $names = $replaces->map(fn (ContentFile $old): string => basename($old->path))->values()->all();
        $off = $replaces->isNotEmpty() && $replaces->every(fn (ContentFile $old): bool => ! $old->isEnabled());

        foreach ([$file['name'], $file['name'].ContentFile::DISABLED_SUFFIX] as $name) {
            throw_if(isset($files[$name]) && ! in_array($name, $names, true), StepFailed::class, Text::get('errors.name_taken_first', ['name' => $name]));
        }

        // Left behind by a change that was stopped for good.
        $this->delete($server, $folder, array_filter(array_map(strval(...), array_keys($files)), fn (string $name): bool => preg_match('/^\.quarry-.*\.part$/D', $name) === 1
            || in_array($name, array_map(fn (string $old): string => $old.self::OLD, $names), true)));

        $part = '.quarry-'.substr($file['hash'], 0, 16).'.part';
        try {
            $this->pulls->pull($server, $file['url'], '/'.$folder, ['filename' => $part, 'use_header' => false, 'foreground' => false]);
        } catch (DaemonConnectionException $exception) {
            // The node may not download from the internet, or is busy doing so.
            throw_unless($exception->getStatusCode() === 400, $exception);
            try {
                $this->files->copyFrom($file['url'], ModrinthSource::userAgent(), $server, $folder.'/'.$part, $file['size'], $file['hash'], $file['algorithm']);
            } catch (StepFailed $failure) {
                $this->delete($server, $folder, [$part]);

                throw $failure;
            }
        }

        $change->update(['phase' => 'download', 'state' => [
            'part' => $part,
            'name' => $file['name'].($off ? ContentFile::DISABLED_SUFFIX : ''),
            'replaces' => $names,
            'seen' => 0,
            'since' => now()->getTimestamp(),
        ]]);
    }

    private function download(Server $server, string $folder, Change $change, Version $version): void
    {
        $state = $change->state;
        $size = $this->folder->files($server, $folder)[$state['part']]['size'] ?? 0;
        if ($size === $version->file['size']) {
            $change->update(['phase' => 'backup', 'state' => [...$state, 'seen' => $size]]);

            return;
        }

        if ($size > $version->file['size'] || ($size <= $state['seen'] && now()->getTimestamp() - $state['since'] > self::STALL_SECONDS)) {
            $this->delete($server, $folder, [$state['part']]);

            throw new StepFailed(Text::get('errors.incomplete', ['name' => $version->file['name']]));
        }

        if ($size > $state['seen']) {
            $change->update(['state' => [...$state, 'seen' => $size, 'since' => now()->getTimestamp()]]);
        }

        Sleep::for(300)->milliseconds();
    }

    private function backup(Server $server, string $folder, Change $change): void
    {
        $files = $this->folder->files($server, $folder);
        $left = array_filter($change->state['replaces'], fn (string $name): bool => isset($files[$name]));
        $this->rename($server, $folder, $left, fn (string $name): array => [$name, $name.self::OLD]);
        $change->update(['phase' => 'swap']);
    }

    private function swap(Server $server, string $folder, Change $change, Version $version): void
    {
        ['part' => $part, 'name' => $name, 'replaces' => $replaces] = $change->state;
        if (isset($this->folder->files($server, $folder)[$part])) {
            $this->rename($server, $folder, [$part], fn (): array => [$part, $name]);
        }

        $files = $this->folder->files($server, $folder);
        throw_unless(
            ($files[$name]['size'] ?? null) === $version->file['size'] && array_intersect_key($files, array_flip(array_diff($replaces, [$name]))) === [],
            StepFailed::class,
            Text::get('errors.not_placed', ['name' => $version->file['name']]),
        );
        $change->update(['phase' => 'clean']);
    }

    /** @param array<string, mixed> $step */
    private function clean(Server $server, string $folder, Change $change, Version $version, array $step): void
    {
        ['name' => $name, 'replaces' => $replaces] = $change->state;
        $this->delete($server, $folder, array_map(fn (string $old): string => $old.self::OLD, $replaces));

        $path = $folder.'/'.$name;
        ContentFile::query()->where('server_uuid', $server->uuid)
            ->whereIn('path_hash', array_map(fn (string $old): string => sha1($folder.'/'.$old), array_diff($replaces, [$name])))
            ->delete();
        ContentFile::query()->updateOrCreate(['server_uuid' => $server->uuid, 'path_hash' => sha1($path)], [
            'path' => $path,
            ...$this->folder->files($server, $folder)[$name] ?? throw new StepFailed(Text::get('errors.named_gone', ['name' => $name])),
            'status' => ContentFile::KNOWN,
            'sha512' => $version->file['algorithm'] === 'sha512' ? $version->file['hash'] : null,
            'source' => Catalog::sourceOf($version->projectId),
            'project_id' => $version->projectId,
            'version_id' => $version->id,
            'version' => $version->number,
            'details' => $version->toArray(),
            'title' => $step['title'],
            'icon_url' => $step['icon'] ?? null,
        ]);
        $this->finish($server, $change);
    }

    private function restore(Server $server, string $folder, Change $change): void
    {
        ['part' => $part, 'name' => $name, 'replaces' => $replaces] = $change->state;
        $files = $this->folder->files($server, $folder);

        // Without a moved-aside copy, the file with this name is still the old one.
        $isNew = ! in_array($name, $replaces, true) || isset($files[$name.self::OLD]);
        $this->delete($server, $folder, array_filter([$part, $isNew ? $name : ''], fn (string $file): bool => isset($files[$file])));
        $this->rename($server, $folder, array_filter($replaces, fn (string $old): bool => isset($files[$old.self::OLD])), fn (string $old): array => [$old.self::OLD, $old]);
        $change->update(['status' => Change::FAILED]);
    }

    private function fail(Change $change, string $message, string $folder): void
    {
        if (isset($change->steps[$change->position]['pack'])) {
            $change->update($this->packs->failure($change, $message));

            return;
        }

        if ($change->phase === 'restore') {
            $kept = array_map(fn (string $old): string => $folder.'/'.$old.self::OLD, $change->state['replaces']);
            $message = $kept === [] ? (string) $change->error : Text::get('errors.not_restored', ['error' => (string) $change->error, 'names' => implode(', ', $kept)]);
        }

        // From here on the jars may have moved, so they have to be put back first.
        $change->update(in_array($change->phase, ['backup', 'swap'], true)
            ? ['phase' => 'restore', 'error' => $message]
            : ['status' => Change::FAILED, 'error' => $message]);
    }

    private function finish(Server $server, Change $change): void
    {
        ServerRecord::markChanged($server);
        $position = $change->position + 1;
        $change->update([
            'position' => $position,
            'phase' => 'start',
            'state' => [],
            'status' => $position === count($change->steps) ? Change::DONE : Change::RUNNING,
        ]);
    }

    /** @param array<string> $names */
    private function delete(Server $server, string $folder, array $names): void
    {
        if ($names !== []) {
            $this->deletes->delete($server, '/'.$folder, array_values($names));
        }
    }

    /**
     * @param  array<string>  $names
     * @param  callable(string): array{string, string}  $move  from and to
     */
    private function rename(Server $server, string $folder, array $names, callable $move): void
    {
        if ($names !== []) {
            $this->renames->rename($server, '/'.$folder, array_map(
                fn (string $name): array => array_combine(['from', 'to'], $move($name)),
                array_values($names),
            ));
        }
    }
}
