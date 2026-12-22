<?php

declare(strict_types=1);

namespace Quarry\Platform;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Quarry\Models\ServerRecord;
use Quarry\Text;
use Quarry\Wings\ServerFiles;
use Quarry\Wings\ServerFolder;
use Throwable;

/**
 * Trusts, in order: the current log, what an earlier log or the user said, then the egg.
 * Logs rotate and can lack the version, so what they said is stored.
 */
final readonly class PlatformDetector
{
    /** The lines that matter come first, though a modded server can print a lot before them. */
    private const int LOG_BYTES = 131_072;

    private const int CACHE_SECONDS = 60;

    private const string LOG = 'latest.log';

    public function __construct(private ServerFiles $files, private ServerFolder $folder) {}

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
        abort_unless($platform->software instanceof Software, 409, Text::get('errors.unsupported'));

        return $platform;
    }

    /** The platform, when it is known well enough to choose files for it. */
    public function known(Server $server): Platform
    {
        $platform = $this->supported($server);
        abort_if($platform->minecraft === null, 409, Text::get('errors.version_unknown'));

        return $platform;
    }

    /** The version of Fabric Loader or Quilt Loader, if the log or the egg says so. */
    public function loader(Server $server): ?string
    {
        $variables = $this->variables($server);

        return LogReader::loader($this->log($server))
            ?? array_find(array_map(fn (string $name): ?string => $variables[$name] ?? null, EggReader::LOADER_VARIABLES), EggReader::isVersion(...));
    }

    /** @return list<array{name: string, value: string}> what to set on the Startup page to get these versions */
    public function variablesFor(Server $server, string $minecraft, string $loader): array
    {
        $wanted = [];
        foreach ($server->variables()->get() as $variable) {
            $value = match (true) {
                in_array($variable->env_variable, EggReader::VERSION_VARIABLES, true) => $minecraft,
                in_array($variable->env_variable, EggReader::LOADER_VARIABLES, true) => $loader,
                default => null,
            };
            if ($value !== null) {
                $wanted[] = ['name' => $variable->name, 'value' => $value];
            }
        }

        return $wanted;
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
        $egg = EggReader::read($server->egg->name, $this->variables($server));

        // The egg names no Minecraft software and accepts no EULA: another game, so leave its files alone.
        if (! $egg instanceof Detection && ! in_array('eula', $server->egg->inherit_features ?? [], true)) {
            return [null, null, false];
        }

        $log = LogReader::read($this->log($server));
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

    /** @return array<string, string|null> by name in the environment */
    private function variables(Server $server): array
    {
        return $server->variables()->get()->mapWithKeys(fn ($variable): array => [$variable->env_variable => $variable->server_value ?? $variable->default_value])->all();
    }

    private function log(Server $server): string
    {
        try {
            return $this->isLogOutdated($server) ? '' : $this->files->head($server, 'logs/'.self::LOG, self::LOG_BYTES) ?? '';
        } catch (ConnectionException|RequestException) {
            return '';
        }
    }

    /** Whether the server was installed anew since it last ran, possibly with another version. */
    private function isLogOutdated(Server $server): bool
    {
        if ($server->installed_at === null) {
            return false;
        }

        try {
            $written = $this->folder->files($server, 'logs')[self::LOG]['modified'] ?? '';

            return $written !== '' && CarbonImmutable::parse($written) < $server->installed_at;
        } catch (Throwable) {
            return false;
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
