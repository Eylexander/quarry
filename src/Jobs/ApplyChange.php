<?php

declare(strict_types=1);

namespace Quarry\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Traits\Localizable;
use Pterodactyl\Facades\LogTarget;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Quarry\Content\ChangeLock;
use Quarry\Content\Installer;
use Quarry\Models\Change;
use Quarry\Platform\PlatformDetector;
use Quarry\Platform\Software;

/** Works on a server's change for a while and queues itself again if there is more. */
final class ApplyChange implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Localizable;
    use Queueable;

    private const int SECONDS = 15;

    /** Below the 90 seconds after which the panel's queue hands a job to another worker. */
    public int $timeout = 80;

    public int $tries = 1;

    public int $uniqueFor = 120;

    /** A job does not know which language its errors have to be in, so it is told. */
    private readonly string $language;

    public function __construct(private readonly string $serverUuid, ?string $language = null)
    {
        $this->language = $language ?? app()->getLocale();
    }

    public function uniqueId(): string
    {
        return $this->serverUuid;
    }

    public function handle(Installer $installer, PlatformDetector $detector, ChangeLock $lock): void
    {
        $server = Server::query()->where('uuid', $this->serverUuid)->first();
        if (! $server instanceof Server) {
            return;
        }

        $more = $lock->forJob($this->serverUuid, function () use ($server, $installer, $detector): bool {
            $change = Change::query()->find($this->serverUuid);
            $software = $detector->detect($server)->software;
            if ($change?->isRunning() !== true || ! $software instanceof Software) {
                return false;
            }

            // A job has no signed-in user, so the activity log has to be told who asked.
            $user = User::query()->find($change->user_id);
            if ($user instanceof User) {
                LogTarget::setActor($user);
            }

            try {
                return $this->withLocale($this->language, fn (): bool => $installer->run($server, $software, $change, self::SECONDS));
            } finally {
                LogTarget::reset();
            }
        });

        if ($more) {
            self::dispatch($this->serverUuid, $this->language);
        }
    }
}
