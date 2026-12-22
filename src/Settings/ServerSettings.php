<?php

declare(strict_types=1);

namespace Quarry\Settings;

use Pterodactyl\Contracts\Files\WritesFileContents;
use Pterodactyl\Models\Server;
use Quarry\Models\ServerRecord;
use Quarry\Platform\PlatformDetector;
use Quarry\Text;
use Quarry\Wings\Console;
use Quarry\Wings\TextFiles;

/** The server.properties of a server. */
final readonly class ServerSettings
{
    public const string FILE = 'server.properties';

    private const string WHITELIST = 'white-list';

    private const string DIFFICULTY = 'difficulty';

    public function __construct(
        private TextFiles $files,
        private WritesFileContents $writes,
        private Console $console,
        private PlatformDetector $detector,
    ) {}

    /** Null until the server has started once, because the game makes the file. */
    public function read(Server $server): ?PropertiesFile
    {
        $text = $this->files->read($server, self::FILE);

        return $text === null ? null : PropertiesFile::parse($text);
    }

    /** @return list<array{id: string, fields: list<array<string, mixed>>}> */
    public function describe(Server $server, PropertiesFile $file): array
    {
        $values = $file->all();
        $managed = $this->managed($server);
        $keepsDifficulty = $this->keepsDifficulty($server);
        $order = array_flip(array_keys(Schema::settings()));
        uksort($values, fn (int|string $a, int|string $b): int => [$order[$a] ?? PHP_INT_MAX, (string) $a] <=> [$order[$b] ?? PHP_INT_MAX, (string) $b]);

        $fields = array_fill_keys(Schema::GROUPS, []);
        foreach ($values as $key => $value) {
            $setting = Schema::of((string) $key)->for($value);
            $field = $setting->payload($value, in_array((string) $key, $managed, true));
            if ($key === self::DIFFICULTY && $keepsDifficulty) {
                $field['help'] = Text::get('settings.difficulty_live');
            }

            $fields[$setting->group][] = $field;
        }

        return array_map(fn (string $id): array => ['id' => $id, 'fields' => $fields[$id]], Schema::GROUPS);
    }

    /**
     * Applies the changes to the file as it is now, so that edits made elsewhere stay.
     *
     * @param  list<array{key: string, from: string, to: string}>  $changes
     *
     * @throws SettingsConflict when one of the values is no longer what the user saw
     */
    public function save(Server $server, array $changes): PropertiesFile
    {
        $file = $this->read($server) ?? abort(409, Text::get('errors.settings_none'));
        $managed = $this->managed($server);
        $conflicts = [];
        $changed = [];
        foreach ($changes as ['key' => $key, 'from' => $from, 'to' => $to]) {
            $current = $file->get($key);
            $setting = Schema::of($key);
            abort_if($current === null, 422, Text::get('errors.setting_unknown', ['label' => $setting->label()]));
            abort_if(in_array($key, $managed, true), 422, Text::get('errors.setting_managed', ['label' => $setting->label()]));
            $problem = $setting->for($current)->problem($to);
            abort_if($problem !== null, 422, $problem);

            if ($current === $to) {
                continue;
            }

            if ($current !== $from) {
                $conflicts[] = ['key' => $key, 'value' => $current];
            }

            $changed[$key] = $to;
        }

        throw_if($conflicts !== [], SettingsConflict::class, $conflicts);
        if ($changed === []) {
            return $file;
        }

        foreach ($changed as $key => $value) {
            $file->set((string) $key, $value);
        }

        // Before the file is written: this command makes the game write the whole file with the
        // values it started with, which would undo every other change made since.
        $whitelist = $changed[self::WHITELIST] ?? null;
        if (in_array($whitelist, ['true', 'false'], true) && $this->console->state($server) === 'running') {
            $applied = $this->console->send(
                $server,
                $whitelist === 'true' ? 'whitelist on' : 'whitelist off',
                fn (): bool => $this->read($server)?->get(self::WHITELIST) === $whitelist,
            );
            if ($applied) {
                unset($changed[self::WHITELIST]);
            }
        }

        $this->writes->write($server, '/'.self::FILE, (string) $file);

        // The value was checked to be one of the choices, or is text that no console may get.
        $difficulty = $changed[self::DIFFICULTY] ?? null;
        if (in_array($difficulty, Schema::of(self::DIFFICULTY)->options, true) && $this->keepsDifficulty($server) && $this->console->state($server) === 'running') {
            foreach (['overworld', 'the_nether', 'the_end'] as $world) {
                $this->console->tell($server, "execute in minecraft:{$world} run difficulty {$difficulty}");
            }

            unset($changed[self::DIFFICULTY]);
        }

        if ($changed !== []) {
            ServerRecord::markChanged($server);
        }

        return $file;
    }

    private function keepsDifficulty(Server $server): bool
    {
        return $this->detector->detect($server)->software?->keepsDifficultyPerWorld() === true;
    }

    /** @return list<string> the keys that Wings sets each time the server starts */
    private function managed(Server $server): array
    {
        $files = json_decode($server->egg->inherit_config_files ?? '', true);

        return array_map(strval(...), array_keys($files[self::FILE]['find'] ?? []));
    }
}
