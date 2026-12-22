<?php

declare(strict_types=1);

namespace Quarry\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Pterodactyl\Models\Server;
use Quarry\Content\ChangeLock;
use Quarry\Content\RestartCheck;
use Quarry\Platform\PlatformDetector;
use Quarry\Settings\PropertiesFile;
use Quarry\Settings\ServerSettings;
use Quarry\Settings\SettingsConflict;

final readonly class SettingsController
{
    public function __construct(
        private PlatformDetector $detector,
        private ServerSettings $settings,
        private RestartCheck $restart,
        private ChangeLock $lock,
    ) {}

    public function show(Request $request, Server $server): JsonResponse
    {
        abort_unless($request->user()->can('ext.quarry.settings', $server), 403);
        $this->detector->supported($server);

        return $this->payload($server, $this->settings->read($server));
    }

    public function update(Request $request, Server $server): JsonResponse
    {
        abort_unless($request->user()->can('ext.quarry.settings', $server), 403);
        $this->detector->supported($server);

        // Not from the request, where the panel trims texts and turns empty ones into null.
        ['changes' => $changes] = Validator::make((array) json_decode($request->getContent(), true), [
            'changes' => ['required', 'list', 'max:200'],
            'changes.*.key' => ['required', 'string'],
            'changes.*.from' => ['present', 'string'],
            'changes.*.to' => ['present', 'string'],
        ])->validate();

        try {
            return $this->payload($server, $this->lock->forRequest($server, fn (): PropertiesFile => $this->settings->save($server, $changes)));
        } catch (SettingsConflict $conflict) {
            return new JsonResponse([
                'errors' => [['code' => 'SettingsConflict', 'status' => '409', 'detail' => $conflict->getMessage()]],
                'conflicts' => $conflict->conflicts,
            ], 409);
        }
    }

    private function payload(Server $server, ?PropertiesFile $file): JsonResponse
    {
        return new JsonResponse([
            'exists' => $file instanceof PropertiesFile,
            'groups' => $file instanceof PropertiesFile ? $this->settings->describe($server, $file) : [],
            'restart' => $this->restart->isNeeded($server),
        ]);
    }
}
