<?php

declare(strict_types=1);

namespace Quarry;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Pterodactyl\Events\ActivityLogged;
use Pterodactyl\Events\Server\OperationCompleted;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\Backup;
use Pterodactyl\Services\Extensions\ExtensionSettingDefinition;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;
use Quarry\Content\Inventory;
use Quarry\Models\Change;
use Quarry\Models\ServerPack;
use Quarry\Platform\PlatformDetector;
use Quarry\Sources\CurseForgeSource;

final class QuarryProvider extends ExtensionProvider
{
    public function boot(): void
    {
        $this->registerApiRoutes();
        $this->loadExtensionTranslations();

        $this->registerPermissions('Manage Minecraft mods, plugins and settings with Quarry.', [
            'view' => 'View the installed mods and plugins.',
            'content' => 'Install, update, turn off and remove mods, plugins and modpacks. This lets the user run any code on the server, like uploading files does.',
            'settings' => 'View and change the Minecraft settings, including passwords in them, the whitelist, operators and bans. This lets the user become an operator in the game.',
        ]);

        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), [
            ExtensionSettingDefinition::make(CurseForgeSource::KEY, 'curseforge_key', '', ['nullable', 'string', 'max:200'])
                ->label('CurseForge API key')
                ->help('Optional and experimental. With a key, Quarry also finds and updates mods and plugins from CurseForge. You get one at console.curseforge.com.')
                ->field('password')
                ->secret(),
        ]));

        $this->listenToServerOperations(function (OperationCompleted $event): void {
            if ($event->operation === 'delete' && $event->successful) {
                $this->app->make(Inventory::class)->forget($event->serverUuid);
                $this->app->make(PlatformDetector::class)->forget($event->serverUuid);
                Change::query()->whereKey($event->serverUuid)->delete();
                ServerPack::query()->whereKey($event->serverUuid)->delete();
            }

            // It may be another version now.
            if ($event->operation === 'reinstall' && $event->successful) {
                $this->app->make(PlatformDetector::class)->forget($event->serverUuid);
            }
        });

        // The panel has no operation for this, only the activity log.
        Event::listen(ActivityLogged::class, function (ActivityLogged $event): void {
            if ($event->is('server:backup.restore-complete')) {
                // What it is about is added right after the event.
                DB::afterCommit(function () use ($event): void {
                    $backup = $event->model->subjects()->with('subject')->get()->pluck('subject')->first(fn (mixed $subject): bool => $subject instanceof Backup);
                    if ($backup instanceof Backup) {
                        rescue(fn () => ServerPack::restored($backup));
                    }
                });
            }
        });
    }
}
