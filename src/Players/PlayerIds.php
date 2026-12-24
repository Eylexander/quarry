<?php

declare(strict_types=1);

namespace Quarry\Players;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Models\Server;
use Quarry\Platform\PlatformDetector;
use Quarry\Settings\PropertiesFile;
use Quarry\Sources\ModrinthSource;
use Quarry\Text;
use Quarry\Wings\TextFiles;
use stdClass;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/** Finds the id under which a stopped server will know a player. */
final readonly class PlayerIds
{
    public function __construct(private TextFiles $files, private PlatformDetector $detector) {}

    /** @return array{uuid: string, name: string} */
    public function find(Server $server, string $name, ?PropertiesFile $settings): array
    {
        // Bedrock players have no Minecraft account to look up.
        $isBedrock = str_starts_with($name, '.');
        if (! $isBedrock && ($settings?->get('online-mode') !== 'false' || $this->isBehindProxy($server))) {
            return $this->account($name);
        }

        return $this->seenBefore($server, $name) ?? ($isBedrock
            ? abort(422, Text::get('errors.player_unknown', ['name' => $name]))
            : ['uuid' => $this->offlineId($name), 'name' => $name]);
    }

    /** @return array{uuid: string, name: string} */
    private function account(string $name): array
    {
        try {
            $response = Http::withUserAgent(ModrinthSource::userAgent())->connectTimeout(5)->timeout(10)
                ->get('https://api.mojang.com/users/profiles/minecraft/'.rawurlencode($name));
            abort_if(in_array($response->status(), [204, 404], true), 422, Text::get('errors.player_no_account', ['name' => $name]));
            $account = $response->throw()->json();
        } catch (ConnectionException|RequestException) {
            abort(502, Text::get('errors.mojang_away'));
        }

        return ['uuid' => $this->dashed($account['id']), 'name' => $account['name']];
    }

    /** @return array{uuid: string, name: string}|null */
    private function seenBefore(Server $server, string $name): ?array
    {
        $players = json_decode($this->files->read($server, 'usercache.json') ?? '');
        foreach (is_array($players) ? $players : [] as $player) {
            if ($player instanceof stdClass && isset($player->name, $player->uuid) && strcasecmp((string) $player->name, $name) === 0) {
                return ['uuid' => (string) $player->uuid, 'name' => (string) $player->name];
            }
        }

        return null;
    }

    /** Whether a proxy checks the accounts and passes their ids on. The server itself then does not check them. */
    private function isBehindProxy(Server $server): bool
    {
        if ($this->detector->supported($server)->software?->folder() === 'mods') {
            return $this->files->read($server, 'config/FabricProxy-Lite.toml') !== null;
        }

        $paper = $this->yaml($server, 'config/paper-global.yml')['proxies'] ?? [];
        // Before 1.19 Paper had its settings elsewhere.
        $velocity = $paper['velocity'] ?? $this->yaml($server, 'paper.yml')['settings']['velocity-support'] ?? [];
        if (($velocity['enabled'] ?? false) === true) {
            return ($velocity['online-mode'] ?? true) === true;
        }

        return ($this->yaml($server, 'spigot.yml')['settings']['bungeecord'] ?? false) === true
            && ($paper['bungee-cord']['online-mode'] ?? true) === true;
    }

    /** @return array<string, mixed> */
    private function yaml(Server $server, string $path): array
    {
        try {
            $values = Yaml::parse($this->files->read($server, $path) ?? '');
        } catch (ParseException) {
            return [];
        }

        return is_array($values) ? $values : [];
    }

    /** What Java's UUID.nameUUIDFromBytes makes of the name, as the game does. */
    private function offlineId(string $name): string
    {
        $hash = md5("OfflinePlayer:{$name}", true);
        $hash[6] = chr(ord($hash[6]) & 0x0F | 0x30);
        $hash[8] = chr(ord($hash[8]) & 0x3F | 0x80);

        return $this->dashed(bin2hex($hash));
    }

    private function dashed(string $id): string
    {
        return preg_replace('/^(.{8})(.{4})(.{4})(.{4})(.{12})$/', '$1-$2-$3-$4-$5', $id) ?? $id;
    }
}
