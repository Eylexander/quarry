<?php

declare(strict_types=1);

namespace Quarry\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Quarry\Content\Scanner;

/**
 * Scans for a while and queues itself again if there is more. The panel's worker stops a job
 * after 60 seconds, and a large modpack takes longer than that to read.
 */
final class ScanContent implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    private const float SECONDS = 20;

    public int $timeout = 55;

    public int $tries = 1;

    public int $uniqueFor = 120;

    public function __construct(private readonly string $serverUuid) {}

    public function uniqueId(): string
    {
        return $this->serverUuid;
    }

    public function handle(Scanner $scanner): void
    {
        $server = Server::query()->where('uuid', $this->serverUuid)->first();
        if (! $server instanceof Server) {
            return;
        }

        $more = Cache::lock("quarry:scan:{$this->serverUuid}", $this->timeout + 5)
            ->get(fn (): bool => $scanner->run($server, self::SECONDS));

        // Without a queue the job runs inside a web request, which must not go on for minutes.
        if ($more && $this->job?->getConnectionName() !== 'sync') {
            self::dispatch($this->serverUuid);
        }
    }
}
