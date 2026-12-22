<?php

declare(strict_types=1);

namespace Quarry\Platform;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Quarry\Models\ServerRecord;
use Quarry\Wings\ServerFiles;

/**
 * Trusts, in order: the current log, what an earlier log or the user said, then the egg.
 * Logs rotate and can lack the version, so what they said is stored.
 */
final readonly class PlatformDetector
{
    /** The lines that matter come first, though a modded server can print a lot before them. */
    private const int LOG_BYTES = 131_072;

    private const int CACHE_SECONDS = 60;

    public function __construct(private ServerFiles $files) {}

    public function detect(Server $server): Platform
    {
        // Kept as plain values: cached objects of an extension fail to load once it is disabled.
        [$software, $minecraft, $manual] = Cache::remember(
            $this->key($server),
            self::CACHE_SECONDS,
            fn (): array => $this->resolve($server),
        );

        return new Platform(Software::tryFrom($software ?? ''), $minecraft, $manual);
    }

    public function supported(Server $server): Platform
    {
        $platform = $this->detect($server);
        abort_unless($platform->software instanceof Software, 409, 'Quarry does not support the software this server runs.');

        return $platform;
    }

    /** The platform, when it is known well enough to choose files for it. */
    public function known(Server $server): Platform
    {
        $platform = $this->supported($server);
        abort_if($platform->minecraft === null, 409, 'Quarry does not know which Minecraft version this server runs.');

        return $platform;
    }

    public function setMinecraft(Server $server, string $minecraft): Platform
    {
        $current = $this->detect($server);
        $this->store($server, $current->software?->value, $minecraft, manual: true);
        Cache::forget($this->key($server));

        return $this->detect($server);
    }

    public function forget(string $serverUuid): void
    {
        ServerRecord::query()->whereKey($serverUuid)->delete();
    }

    /** @return array{string|null, string|null, bool} */
    private function resolve(Server $server): array
    {
        $egg = EggReader::read($server->egg->name, $server->variables()->get()->mapWithKeys(
            fn ($variable): array => [$variable->env_variable => $variable->server_value ?? $variable->default_value],
        )->all());

        // The egg names no Minecraft software and accepts no EULA: another game, so leave its files alone.
        if (! $egg instanceof Detection && ! in_array('eula', $server->egg->inherit_features ?? [], true)) {
            return [null, null, false];
        }

        $log = $this->readLog($server);
        if ($log instanceof Detection) {
            if ($log->minecraft !== null) {
                $this->store($server, $log->software, $log->minecraft, manual: false);
            }

            return [$log->software, $log->minecraft, false];
        }

        $stored = ServerRecord::query()->whereKey($server->uuid)->where('egg_id', $server->egg_id)->first();

        return [
            $stored->software ?? $egg?->software,
            $stored->minecraft ?? $egg?->minecraft,
            $stored->manual ?? false,
        ];
    }

    private function readLog(Server $server): ?Detection
    {
        try {
            return LogReader::read($this->files->head($server, 'logs/latest.log', self::LOG_BYTES) ?? '');
        } catch (ConnectionException|RequestException) {
            return null;
        }
    }

    private function store(Server $server, ?string $software, string $minecraft, bool $manual): void
    {
        ServerRecord::query()->updateOrCreate(
            ['server_uuid' => $server->uuid],
            ['egg_id' => $server->egg_id, 'software' => $software, 'minecraft' => $minecraft, 'manual' => $manual],
        );
    }

    private function key(Server $server): string
    {
        return "quarry:platform:{$server->uuid}:{$server->egg_id}";
    }
}
