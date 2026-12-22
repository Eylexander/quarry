<?php

declare(strict_types=1);

namespace Quarry\Content;

use Pterodactyl\Contracts\Servers\ReadsServerState;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Models\Server;
use Quarry\Models\ServerRecord;

/** Tells whether a server is still running with the content it had before the last change. */
final readonly class RestartCheck
{
    public function __construct(private ReadsServerState $states) {}

    public function isNeeded(Server $server): bool
    {
        $changed = ServerRecord::query()->find($server->uuid)?->changed_at;
        if ($changed === null) {
            return false;
        }

        try {
            $state = $this->states->read($server);
        } catch (DaemonConnectionException) {
            return false;
        }

        return in_array($state->state, ['starting', 'running'], true)
            && now()->subMilliseconds($state->uptime) < $changed;
    }
}
