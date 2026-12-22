<?php

declare(strict_types=1);

namespace Quarry\Content;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Quarry\Models\Change;

/** Lets one request or job at a time change the content of a server. */
final class ChangeLock
{
    private const int WAIT_SECONDS = 5;

    /** Longer than a job may take. */
    private const int HOLD_SECONDS = 85;

    /**
     * For a request: refuses while a change is running.
     *
     * @template T
     *
     * @param  Closure(): T  $do
     * @return T
     */
    public function forRequest(Server $server, Closure $do): mixed
    {
        try {
            return $this->lock($server->uuid)->block(self::WAIT_SECONDS, function () use ($server, $do): mixed {
                abort_if(Change::query()->find($server->uuid)?->isRunning() === true, 409, 'Another change to this server is still running.');

                return $do();
            });
        } catch (LockTimeoutException) {
            abort(409, 'Another change to this server is still running.');
        }
    }

    /**
     * For the job: does nothing when another one is at work.
     *
     * @param  Closure(): bool  $do
     */
    public function forJob(string $serverUuid, Closure $do): bool
    {
        return (bool) $this->lock($serverUuid)->get($do);
    }

    private function lock(string $serverUuid): \Illuminate\Contracts\Cache\Lock
    {
        return Cache::lock("quarry:change:{$serverUuid}", self::HOLD_SECONDS);
    }
}
