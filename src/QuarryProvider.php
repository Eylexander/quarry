<?php

declare(strict_types=1);

namespace Quarry;

use Pterodactyl\Events\Server\OperationCompleted;
use Pterodactyl\Extensions\ExtensionProvider;
use Quarry\Content\Inventory;
use Quarry\Models\Change;
use Quarry\Platform\PlatformDetector;

final class QuarryProvider extends ExtensionProvider
{
    public function boot(): void
    {
        $this->registerApiRoutes();

        $this->registerPermissions('Manage Minecraft mods and plugins with Quarry.', [
            'view' => 'View the installed mods and plugins.',
            'content' => 'Install, update, turn off and remove mods and plugins. This lets the user run any code on the server, like uploading files does.',
        ]);

        $this->listenToServerOperations(function (OperationCompleted $event): void {
            if ($event->operation === 'delete' && $event->successful) {
                $this->app->make(Inventory::class)->forget($event->serverUuid);
                $this->app->make(PlatformDetector::class)->forget($event->serverUuid);
                Change::query()->whereKey($event->serverUuid)->delete();
            }
        });
    }
}
