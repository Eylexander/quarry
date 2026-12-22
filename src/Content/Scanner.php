<?php

declare(strict_types=1);

namespace Quarry\Content;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Quarry\Models\ContentFile;
use Quarry\Sources\ModrinthSource;
use Quarry\Sources\SourceUnavailable;
use Quarry\Wings\ServerFiles;
use RuntimeException;

/** Works out what the jars of a server are: first their hashes, then who published them. */
final readonly class Scanner
{
    /** How long a failure is shown, and the scan left alone, before it is tried again. */
    private const int ERROR_SECONDS = 60;

    public function __construct(private ServerFiles $files, private ModrinthSource $source) {}

    /**
     * Scans until everything is done or the time is up.
     *
     * @return bool whether there is more to do
     */
    public function run(Server $server, float $seconds): bool
    {
        $deadline = microtime(true) + $seconds;
        foreach ($this->files($server, ContentFile::PENDING)->lazyById(50) as $file) {
            if (microtime(true) >= $deadline) {
                break;
            }

            try {
                $file->update(['sha512' => $this->files->sha512($server, $file->path, $file->size), 'status' => ContentFile::HASHED]);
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

        return $this->files($server, ContentFile::PENDING)->exists();
    }

    /** @return 'node'|'source'|null */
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
            $found = $this->source->identify($files->pluck('sha512')->unique()->values()->all());
        } catch (SourceUnavailable) {
            return false;
        }

        foreach ($files as $file) {
            $file->update(isset($found[$file->sha512])
                ? [...$found[$file->sha512], 'source' => ModrinthSource::ID, 'status' => ContentFile::KNOWN]
                : ['status' => ContentFile::UNKNOWN]);
        }

        return true;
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
