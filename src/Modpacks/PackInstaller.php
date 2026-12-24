<?php

declare(strict_types=1);

namespace Quarry\Modpacks;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Pterodactyl\Contracts\Backups\InitiatesBackups;
use Pterodactyl\Contracts\Files\ChangesFilePermissions;
use Pterodactyl\Contracts\Files\DecompressesFiles;
use Pterodactyl\Contracts\Files\DeletesFiles;
use Pterodactyl\Contracts\Files\PullsFiles;
use Pterodactyl\Contracts\Files\RenamesFiles;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Exceptions\Service\Backup\TooManyBackupsException;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;
use Quarry\Content\StepFailed;
use Quarry\Models\Change;
use Quarry\Models\ContentFile;
use Quarry\Models\ServerPack;
use Quarry\Models\ServerRecord;
use Quarry\Sources\ModrinthSource;
use Quarry\Text;
use Quarry\Wings\Console;
use Quarry\Wings\ServerFiles;
use Quarry\Wings\ServerFolder;
use Quarry\Wings\ServerTree;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Installs a modpack as one step of a change. Everything is first downloaded and unpacked in a
 * folder of its own. Only then are the old files moved aside and the new ones moved in, and if
 * that fails the old ones are moved back. Like in Installer, each phase can be repeated.
 * Removing a modpack is the same with nothing new.
 */
final readonly class PackInstaller
{
    /** The server ignores both folders. */
    public const string NEW = '.quarry-pack';

    private const string OLD = '.quarry-old';

    /** What Wings allows. */
    private const int DOWNLOADS_AT_ONCE = 3;

    private const int STALL_SECONDS = 30;

    private const int UNPACK_TRIES = 3;

    private const int BATCH = 200;

    public function __construct(
        private ServerFolder $folder,
        private ServerFiles $files,
        private Console $console,
        private InitiatesBackups $backups,
        private PullsFiles $pulls,
        private DecompressesFiles $archives,
        private ChangesFilePermissions $permissions,
        private RenamesFiles $renames,
        private DeletesFiles $deletes,
    ) {}

    /** @return bool whether the pack is installed */
    public function advance(Server $server, Change $change): bool
    {
        if ($change->phase === 'tidy') {
            $this->clear($server, [self::NEW, self::OLD]);

            return true;
        }

        $plan = ServerPack::query()->find($server->uuid)->plan ?? throw new StepFailed(Text::get('errors.pack_forgotten'));
        match ($change->phase) {
            'start' => $this->start($server, $change),
            'saving' => $this->waitForBackup($server, $change),
            'fetch' => $this->fetch($server, $change, $plan),
            'unpack' => $this->unpack($server, $change, $plan),
            'place' => $this->place($server, $change, $plan),
            'undo' => $this->undo($server, $change, $plan),
        };

        return false;
    }

    /** What to do after a failure, as attributes of the change. @return array<string, mixed> */
    public function failure(Change $change, string $message): array
    {
        return match ($change->phase) {
            'place' => ['phase' => 'undo', 'error' => $message],
            'undo' => ['status' => Change::FAILED, 'error' => Text::get('errors.pack_not_undone', ['error' => (string) $change->error, 'folder' => self::OLD])],
            'saving' => ['status' => Change::FAILED, 'error' => Text::get('errors.pack_unchanged', ['error' => $message]), 'state' => []],
            default => ['status' => Change::FAILED, 'error' => Text::get('errors.pack_unchanged', ['error' => $message])],
        };
    }

    public function discard(Server $server): void
    {
        $this->clear($server, [self::NEW]);
    }

    private function start(Server $server, Change $change): void
    {
        $this->mustBeStopped($server);
        $step = $change->steps[$change->position];
        if (! $step['pack']['backup'] || isset($change->state['backup'])) {
            $change->update(['phase' => isset($change->state['backup']) ? 'saving' : 'fetch']);

            return;
        }

        try {
            $backup = $this->backups->initiate($server, mb_substr(Text::get(($step['pack']['removes'] ?? false) ? 'messages.backup_names.remove' : 'messages.backup_names.install', ['title' => $step['title']]), 0, 191));
        } catch (TooManyBackupsException) {
            throw new StepFailed(Text::get('errors.backup_full'));
        } catch (TooManyRequestsHttpException) {
            throw new StepFailed(Text::get('errors.backup_often'));
        }

        $change->update(['phase' => 'saving', 'state' => ['backup' => $backup->uuid]]);
    }

    private function waitForBackup(Server $server, Change $change): void
    {
        $backup = $server->backups()->where('uuid', $change->state['backup'])->first();
        throw_unless($backup instanceof Backup, StepFailed::class, Text::get('errors.backup_deleted'));
        if ($backup->completed_at === null) {
            Sleep::for(2)->seconds();

            return;
        }

        throw_unless($backup->is_successful, StepFailed::class, Text::get('errors.backup_failed'));
        $change->update(['phase' => 'fetch']);
    }

    /** @param array<string, mixed> $plan */
    private function fetch(Server $server, Change $change, array $plan): void
    {
        $parts = [];
        foreach ($plan['downloads'] as $file) {
            $parts[$this->part($file)] = $file;
        }

        if ($plan['archive'] !== null) {
            $parts[$this->archive($plan)] = ['path' => Text::get('messages.stages.archive'), ...$plan['archive']];
        }

        $there = $this->folder->files($server, self::NEW);
        $now = now()->getTimestamp();
        $active = $change->state['active'] ?? [];
        $retried = $change->state['retried'] ?? [];
        $waiting = [];
        $bytes = 0;
        foreach ($parts as $name => $file) {
            $size = $there[$name]['size'] ?? 0;
            $bytes += min($size, $file['size']);
            if ($size === $file['size']) {
                unset($active[$name]);
            } elseif (! isset($active[$name])) {
                $waiting[] = $name;
            } elseif ($size > $active[$name][0] && $size < $file['size']) {
                $active[$name] = [$size, $now];
            } elseif ($size > $file['size'] || $now - $active[$name][1] > self::STALL_SECONDS) {
                // Wings does not report why a download ended. Passed through the panel it may still work.
                throw_if(in_array($name, $retried, true), StepFailed::class, Text::get('errors.incomplete', ['name' => basename($file['path'])]));
                $this->deletes->delete($server, '/'.self::NEW, [$name]);
                $change->update(['state' => [...$change->state, 'retried' => [...$retried, $name], 'active' => array_diff_key($active, [$name => true])]]);
                $this->copy($server, $name, $file);

                return;
            }
        }

        $left = count($waiting) + count($active);
        if ($left === 0) {
            $change->update(['phase' => 'unpack', 'state' => [...$change->state, 'active' => [], 'done' => count($parts), 'bytes' => $bytes]]);

            return;
        }

        foreach (array_slice($waiting, 0, self::DOWNLOADS_AT_ONCE - count($active)) as $name) {
            $file = $parts[$name];
            try {
                $this->pulls->pull($server, $file['url'], '/'.self::NEW, ['filename' => $name, 'use_header' => false, 'foreground' => false]);
            } catch (DaemonConnectionException $exception) {
                throw_unless($exception->getStatusCode() === 400, $exception);
                // The node still counts a download that just ended, or may not download at all.
                if ($active !== []) {
                    break;
                }

                $this->copy($server, $name, $file);
                break;
            }

            $active[$name] = [0, $now];
        }

        $change->update(['state' => [...$change->state, 'active' => $active, 'done' => count($parts) - $left, 'bytes' => $bytes]]);
        Sleep::for(300)->milliseconds();
    }

    /** Through the panel. @param array<string, mixed> $file */
    private function copy(Server $server, string $name, array $file): void
    {
        try {
            $this->files->copyFrom($file['url'], ModrinthSource::userAgent(), $server, self::NEW.'/'.$name, $file['size'], $file['sha512']);
        } catch (StepFailed $failure) {
            // It can have the right size and still be wrong, and would then be taken for complete.
            $this->deletes->delete($server, '/'.self::NEW, [$name]);

            throw $failure;
        }
    }

    /** @param array<string, mixed> $plan */
    private function unpack(Server $server, Change $change, array $plan): void
    {
        $this->mustBeStopped($server);
        if ($plan['archive'] !== null) {
            // Counted before, because a job that takes too long is stopped and cannot say so.
            $tries = ($change->state['unpacks'] ?? 0) + 1;
            throw_if($tries > self::UNPACK_TRIES, StepFailed::class, Text::get('errors.pack_unpack_slow'));
            $change->update(['state' => [...$change->state, 'unpacks' => $tries]]);
            $this->archives->decompress($server, '/'.self::NEW, $this->archive($plan));
            // Many archives have no permissions in them, and then Wings gives the files none: the server could not open them.
            foreach (array_chunk(array_column($plan['overrides'], 'entry'), self::BATCH) as $entries) {
                $this->permissions->change($server, '/'.self::NEW, array_map(fn (string $entry): array => ['file' => $entry, 'mode' => '644'], $entries));
            }
        }

        $change->update(['phase' => 'place']);
    }

    /** @param array<string, mixed> $plan */
    private function place(Server $server, Change $change, array $plan): void
    {
        $this->mustBeStopped($server);
        $new = $this->newFiles($plan);
        $tree = new ServerTree($this->folder, $server);
        if (! isset($change->state['foreign'])) {
            // Files that appeared since the plan was made. They are not Quarry's to remove.
            $foreign = array_filter(array_keys($new), fn (string $path): bool => $tree->has($path) && ! in_array($path, $plan['aside'], true));
            $change->update(['state' => [...$change->state, 'foreign' => array_values($foreign)]]);
        }

        $this->move($server, array_filter($plan['aside'], fn (string $path): bool => $tree->has($path) && ! $tree->has(self::OLD.'/'.$path)), fn (string $path): array => [$path, self::OLD.'/'.$path]);
        $this->move($server, array_filter($plan['off'], fn (string $path): bool => $tree->has($path)), fn (string $path): array => [$path, $path.ContentFile::DISABLED_SUFFIX]);

        $tree = new ServerTree($this->folder, $server);
        $this->move($server, array_filter(array_keys($new), fn (string $path): bool => ! $tree->has($path)), fn (string $path): array => [self::NEW.'/'.$new[$path]['from'], $path]);

        $tree = new ServerTree($this->folder, $server);
        foreach ($new as $path => $file) {
            throw_unless(($tree->file($path)['size'] ?? null) === $file['size'], StepFailed::class, Text::get('errors.not_placed', ['name' => $path]));
        }

        foreach ([...$plan['aside'], ...$plan['off']] as $path) {
            throw_if($tree->has($path) && ! isset($new[$path]), StepFailed::class, Text::get('errors.not_removed', ['name' => $path]));
        }

        // Not in the transaction below: a page that lists the folder now may add the same row, which a transaction would not see.
        foreach ($plan['downloads'] as $file) {
            // Its hash is known, so it does not have to be read again to find out what it is.
            if (preg_match('~^mods/[^/]+\.jar(?:\.disabled)?$~D', $file['path']) === 1) {
                ContentFile::query()->updateOrCreate(['server_uuid' => $server->uuid, 'path_hash' => sha1($file['path'])], [
                    'path' => $file['path'], ...$tree->file($file['path']), 'status' => ContentFile::HASHED, 'sha512' => $file['sha512'],
                ]);
            }
        }

        DB::transaction(function () use ($server, $change): void {
            ServerPack::query()->findOrFail($server->uuid)->installed($change->state['backup'] ?? null);
            $change->update(['phase' => 'tidy']);
        });
        ServerRecord::markChanged($server);
    }

    /** @param array<string, mixed> $plan */
    private function undo(Server $server, Change $change, array $plan): void
    {
        $tree = new ServerTree($this->folder, $server);
        $saved = array_values(array_filter($plan['aside'], fn (string $path): bool => $tree->has(self::OLD.'/'.$path)));
        $placed = array_filter(array_keys($this->newFiles($plan)), fn (string $path): bool => $tree->has($path)
            && ! in_array($path, $change->state['foreign'] ?? [], true)
            // Without a copy that was moved aside, this is still the old file.
            && (! in_array($path, $plan['aside'], true) || in_array($path, $saved, true)));
        foreach (array_chunk(array_values($placed), self::BATCH) as $paths) {
            $this->deletes->delete($server, '/', $paths);
        }

        $this->move($server, $saved, fn (string $path): array => [self::OLD.'/'.$path, $path]);
        $this->move($server, array_filter($plan['off'], fn (string $path): bool => ! $tree->has($path) && $tree->has($path.ContentFile::DISABLED_SUFFIX)), fn (string $path): array => [$path.ContentFile::DISABLED_SUFFIX, $path]);
        $this->clear($server, [self::OLD]);
        $change->update(['status' => Change::FAILED, 'error' => Text::get('errors.pack_undone', ['error' => (string) $change->error])]);
    }

    /** @param list<string> $folders */
    private function clear(Server $server, array $folders): void
    {
        try {
            $this->deletes->delete($server, '/', $folders);
        } catch (DaemonConnectionException $exception) {
            // Leftovers do no harm, so they are no reason to call the change failed.
            throw_if($exception->getStatusCode() === 504, $exception);
        }
    }

    private function mustBeStopped(Server $server): void
    {
        throw_unless($this->console->state($server) === 'offline', StepFailed::class, Text::get('errors.pack_running_retry'));
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, array{from: string, size: int}> where each file has to go, and where it is now
     */
    private function newFiles(array $plan): array
    {
        $files = [];
        foreach ($plan['downloads'] as $file) {
            $files[$file['path']] = ['from' => $this->part($file), 'size' => $file['size']];
        }

        foreach ($plan['overrides'] as $file) {
            $files[$file['path']] = ['from' => $file['entry'], 'size' => $file['size']];
        }

        return $files;
    }

    /** Named after its contents, so that what is there already is not downloaded again. @param array<string, mixed> $file */
    private function part(array $file): string
    {
        return sha1($file['path'].$file['sha512']).'.part';
    }

    /** @param array<string, mixed> $plan */
    private function archive(array $plan): string
    {
        return "{$plan['pack']['version_id']}.zip";
    }

    /**
     * @param  array<string>  $paths
     * @param  callable(string): array{string, string}  $move  from and to
     */
    private function move(Server $server, array $paths, callable $move): void
    {
        foreach (array_chunk(array_values($paths), self::BATCH) as $batch) {
            $this->renames->rename($server, '/', array_map(fn (string $path): array => array_combine(['from', 'to'], $move($path)), $batch));
        }
    }
}
