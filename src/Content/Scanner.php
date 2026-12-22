<?php

declare(strict_types=1);

namespace Quarry\Content;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;
use Quarry\Models\ContentFile;
use Quarry\Sources\CurseForgeSource;
use Quarry\Sources\Fingerprint;
use Quarry\Sources\ModrinthSource;
use Quarry\Sources\SourceUnavailable;
use Quarry\Wings\ServerFiles;
use RuntimeException;

/** Works out what the jars of a server are: first their hashes, then who published them. */
final readonly class Scanner
{
    /** How long a failure is shown, and the scan left alone, before it is tried again. */
    private const int ERROR_SECONDS = 60;

    public function __construct(private ServerFiles $files, private ModrinthSource $modrinth, private CurseForgeSource $curseforge) {}

    /**
     * Scans until everything is done or the time is up.
     *
     * @return bool whether there is more to do
     */
    public function run(Server $server, float $seconds): bool
    {
        // A queue worker lives on while an administrator enters or changes the key.
        Extensions::settings('quarry')->all();
        $deadline = microtime(true) + $seconds;
        foreach ($this->files($server, ContentFile::PENDING)->lazyById(50) as $file) {
            if (microtime(true) >= $deadline) {
                break;
            }

            try {
                $file->update(['sha512' => $this->files->hash($server, $file->path, $file->size, 'sha512'), 'status' => ContentFile::HASHED]);
            } catch (ConnectionException) {
                $this->fail($server, 'node');

                return false;
            } catch (RequestException|RuntimeException) {
                // Only this file: it was removed, replaced or made unreadable since it was listed.
                $file->update(['status' => ContentFile::FAILED]);
            }
        }

        if (! $this->identify($server)) {
            $this->fail($server, 'source');

            return false;
        }

        return $this->askCurseForge($server, $deadline)
            && ($this->files($server, ContentFile::PENDING)->exists() || $this->files($server, ContentFile::UNLISTED)->exists());
    }

    /** @return 'node'|'source'|'curseforge'|null */
    public function error(Server $server): ?string
    {
        return Cache::get($this->errorKey($server));
    }

    /** Forgets earlier failures, so that the next scan tries those files again. */
    public function retry(Server $server): void
    {
        Cache::forget($this->errorKey($server));
        $this->files($server, ContentFile::FAILED)->update(['status' => ContentFile::PENDING]);
    }

    private function identify(Server $server): bool
    {
        $files = $this->files($server, ContentFile::HASHED)->get();
        if ($files->isEmpty()) {
            return true;
        }

        try {
            $found = $this->modrinth->identify($files->pluck('sha512')->unique()->values()->all());
        } catch (SourceUnavailable) {
            return false;
        }

        foreach ($files as $file) {
            $file->update(isset($found[$file->sha512])
                ? [...$found[$file->sha512], 'source' => ModrinthSource::ID, 'status' => ContentFile::KNOWN]
                : ['status' => $this->curseforge->isEnabled() ? ContentFile::UNLISTED : ContentFile::UNKNOWN]);
        }

        return true;
    }

    /**
     * Asks CurseForge about what Modrinth does not have. It has a hash of its own, for which the
     * files have to be read once more.
     *
     * @return bool false when that did not work
     */
    private function askCurseForge(Server $server, float $deadline): bool
    {
        if (! $this->curseforge->isEnabled()) {
            $this->files($server, ContentFile::UNLISTED)->update(['status' => ContentFile::UNKNOWN]);

            return true;
        }

        $files = [];
        foreach ($this->files($server, ContentFile::UNLISTED)->lazyById(50) as $file) {
            if (microtime(true) >= $deadline) {
                break;
            }

            try {
                $files[$this->fingerprint($server, $file)][] = $file;
            } catch (ConnectionException) {
                $this->fail($server, 'node');

                return false;
            } catch (RequestException|RuntimeException) {
                $file->update(['status' => ContentFile::FAILED]);
            }
        }

        try {
            $found = $this->curseforge->identify(array_keys($files));
        } catch (SourceUnavailable) {
            $this->fail($server, 'curseforge');

            return false;
        }

        foreach ($files as $fingerprint => $same) {
            foreach ($same as $file) {
                $file->update(['source' => CurseForgeSource::ID, ...(isset($found[$fingerprint])
                    ? [...$found[$fingerprint], 'status' => ContentFile::KNOWN]
                    : ['status' => ContentFile::UNKNOWN])]);
            }
        }

        return true;
    }

    private function fingerprint(Server $server, ContentFile $file): int
    {
        $copy = tempnam(sys_get_temp_dir(), 'quarry') ?: throw new RuntimeException('Cannot make a temporary file.');
        try {
            $this->files->copyTo($server, $file->path, $file->size, $copy);

            return Fingerprint::of($copy);
        } finally {
            unlink($copy);
        }
    }

    private function files(Server $server, string $status): \Illuminate\Database\Eloquent\Builder
    {
        return ContentFile::query()->where('server_uuid', $server->uuid)->where('status', $status);
    }

    private function fail(Server $server, string $reason): void
    {
        Cache::put($this->errorKey($server), $reason, self::ERROR_SECONDS);
    }

    private function errorKey(Server $server): string
    {
        return "quarry:scan-error:{$server->uuid}";
    }
}
