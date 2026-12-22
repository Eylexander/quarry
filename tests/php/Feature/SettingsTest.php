<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Sleep;
use Pterodactyl\Tests\Integration\IntegrationTestCase;

require_once __DIR__.'/helpers.php';

uses(IntegrationTestCase::class, DatabaseTransactions::class);

const PROPERTIES = <<<'TXT'
#Minecraft server properties
#Tue Dec 22 17:39:10 UTC 2026
allow-flight=false
difficulty=easy
gamemode=1
level-type=minecraft\:normal
max-players=20
motd=A Minecraft Server
pvp=true
rcon.password=hunter2
server-ip=0.0.0.0
server-port=25565
some-mod-setting=7
white-list=false

TXT;

beforeEach(function (): void {
    loadQuarry();
    Sleep::fake(syncWithCarbon: true);
    $this->world = FakeWorld::start();
    [$this->user, $this->server] = $this->generateTestAccount();
    useEgg($this->server, 'Fabric');
    $this->server->egg->forceFill(['config_files' => '{"server.properties":{"parser":"properties","find":{"server-ip":"0.0.0.0","server-port":"{{server.build.default.port}}"}}}'])->save();
    $this->url = "/api/client/servers/{$this->server->uuid}/extensions/quarry";
    $this->world->put('logs/latest.log', FABRIC_LOG);
    $this->world->put('server.properties', PROPERTIES);
    $this->actingAs($this->user);

    $this->fields = function (): array {
        $fields = [];
        foreach ($this->getJson("{$this->url}/settings")->assertOk()->json('groups') as $group) {
            foreach ($group['fields'] as $field) {
                $fields[$field['key']] = [...$field, 'group' => $group['id']];
            }
        }

        return $fields;
    };
    /** @param array<string, array{string, string}> $changes key => from and to */
    $this->save = fn (array $changes) => $this->putJson("{$this->url}/settings", ['changes' => array_map(
        fn (string $key, array $change): array => ['key' => $key, 'from' => $change[0], 'to' => $change[1]],
        array_keys($changes),
        $changes,
    )]);
});
afterEach(fn () => Carbon\Carbon::setTestNow());

test('settings are described, and nothing in the file is left out', function (): void {
    $fields = ($this->fields)();
    expect(array_keys($fields))->toEqualCanonicalizing(['allow-flight', 'difficulty', 'gamemode', 'level-type', 'max-players', 'motd', 'pvp', 'rcon.password', 'server-ip', 'server-port', 'some-mod-setting', 'white-list'])
        ->and($fields['max-players'])->toMatchArray(['type' => 'number', 'value' => '20', 'managed' => false, 'group' => 'general'])
        ->and($fields['pvp']['type'])->toBe('switch')
        ->and($fields['difficulty']['type'])->toBe('select')
        ->and(array_column($fields['difficulty']['options'], 'value'))->toBe(['peaceful', 'easy', 'normal', 'hard'])
        ->and($fields['level-type']['value'])->toBe('minecraft:normal')
        ->and($fields['server-port'])->toMatchArray(['managed' => true, 'value' => '25565'])
        ->and($fields['rcon.password']['type'])->toBe('secret')
        ->and($fields['some-mod-setting'])->toMatchArray(['type' => 'text', 'label' => 'some-mod-setting', 'group' => 'advanced']);
});

test('a value the form does not know is shown as text instead of being changed', function (): void {
    // Minecraft 1.12 and older write numbers here.
    expect(($this->fields)()['gamemode'])->toMatchArray(['type' => 'text', 'value' => '1']);
    ($this->save)(['gamemode' => ['1', '2']])->assertOk();
    expect($this->world->files['server.properties'])->toContain("\ngamemode=2\n");
});

test('saving changes only the edited lines', function (): void {
    ($this->save)(['max-players' => ['20', '5'], 'motd' => ['A Minecraft Server', "§aHi\nthere"]])->assertOk()->assertJsonPath('restart', false);
    expect($this->world->files['server.properties'])->toBe(str_replace(
        ['max-players=20', 'motd=A Minecraft Server'],
        ['max-players=5', 'motd=\u00a7aHi\nthere'],
        PROPERTIES,
    ));
});

test('spaces around a text and empty texts are kept', function (): void {
    ($this->save)(['motd' => ['A Minecraft Server', '   centred ']])->assertOk();
    expect(($this->fields)()['motd']['value'])->toBe('   centred ');
    ($this->save)(['motd' => ['   centred ', '']])->assertOk();
    expect($this->world->files['server.properties'])->toContain("\nmotd=\n");
});

test('an edit made elsewhere is not overwritten', function (): void {
    $this->world->files['server.properties'] = str_replace('max-players=20', 'max-players=30', PROPERTIES);
    ($this->save)(['max-players' => ['20', '5'], 'pvp' => ['true', 'false']])->assertStatus(409)
        ->assertJsonPath('conflicts', [['key' => 'max-players', 'value' => '30']]);
    expect($this->world->files['server.properties'])->toContain('pvp=true')->toContain('max-players=30');

    ($this->save)(['pvp' => ['true', 'false']])->assertOk();
    expect($this->world->files['server.properties'])->toContain('pvp=false')->toContain('max-players=30');
});

test('values that make no sense are refused', function (string $key, string $from, string $to): void {
    ($this->save)([$key => [$from, $to]])->assertUnprocessable();
    expect($this->world->files['server.properties'])->toBe(PROPERTIES);
})->with([
    'set by the panel' => ['server-port', '25565', '25566'],
    'not in the file' => ['enable-rcon', 'false', 'true'],
    'not a number' => ['max-players', '20', 'many'],
    'too small' => ['max-players', '20', '-1'],
    'not a choice' => ['difficulty', 'easy', 'nightmare'],
    'not on or off' => ['pvp', 'true', 'yes'],
    'a line break where none belongs' => ['some-mod-setting', '7', "7\nop-permission-level=4"],
    'too long' => ['motd', 'A Minecraft Server', str_repeat('a', 3000)],
]);

test('a server that never started has no settings yet', function (): void {
    unset($this->world->files['server.properties']);
    $this->getJson("{$this->url}/settings")->assertOk()->assertJsonPath('exists', false)->assertJsonPath('groups', []);
    ($this->save)(['pvp' => ['true', 'false']])->assertStatus(409);
    expect($this->world->files)->not->toHaveKey('server.properties');
});

test('a node that fails is an error, not a missing file', function (): void {
    $this->world->wingsDown = true;
    $this->getJson("{$this->url}/settings")->assertStatus(504);
});

test('settings of a running server need a restart', function (): void {
    $this->world->state = ['state' => 'running', 'utilization' => ['uptime' => 60_000]];
    ($this->save)(['pvp' => ['true', 'false']])->assertOk()->assertJsonPath('restart', true);
});

test('the whitelist is switched at once on a running server, and saved edits survive it', function (): void {
    $this->world->state = ['state' => 'running', 'utilization' => ['uptime' => 60_000]];
    ($this->save)(['max-players' => ['20', '5']])->assertOk();

    // The game writes the values it started with, so it drops what was saved since.
    $this->world->onCommand = function (string $command): void {
        $this->world->files['server.properties'] = str_replace('white-list=false', $command === 'whitelist on' ? 'white-list=true' : 'white-list=false', PROPERTIES);
    };
    ($this->save)(['white-list' => ['false', 'true'], 'pvp' => ['true', 'false']])->assertOk();

    expect($this->world->commands)->toBe(['whitelist on'])
        ->and($this->world->files['server.properties'])->toBe(str_replace(['max-players=20', 'pvp=true', 'white-list=false'], ['max-players=5', 'pvp=false', 'white-list=true'], PROPERTIES));
});

test('switching only the whitelist needs no restart', function (): void {
    $this->world->state = ['state' => 'running', 'utilization' => ['uptime' => 60_000]];
    $this->world->onCommand = fn () => $this->world->files['server.properties'] = str_replace('white-list=false', 'white-list=true', PROPERTIES);
    ($this->save)(['white-list' => ['false', 'true']])->assertOk()->assertJsonPath('restart', false);
});

test('a running server that ignores the command gets the setting after a restart', function (): void {
    $this->world->state = ['state' => 'running', 'utilization' => ['uptime' => 60_000]];
    ($this->save)(['white-list' => ['false', 'true']])->assertOk()->assertJsonPath('restart', true);
    expect($this->world->files['server.properties'])->toContain('white-list=true');
});

test('the whitelist of a stopped server is only written', function (): void {
    ($this->save)(['white-list' => ['false', 'true']])->assertOk();
    expect($this->world->commands)->toBe([])->and($this->world->files['server.properties'])->toContain('white-list=true');
});

test('Paper ignores the difficulty in the file for worlds it has, so a running one is told for each', function (): void {
    useEgg($this->server, 'Paper');
    $this->world->put('logs/latest.log', PAPER_LOG);
    expect(($this->fields)()['difficulty']['help'])->toContain('while the server is running');

    ($this->save)(['difficulty' => ['easy', 'normal']])->assertOk();
    expect($this->world->commands)->toBe([]);

    $this->world->state = ['state' => 'running', 'utilization' => ['uptime' => 60_000]];
    $this->travel(5)->minutes();
    ($this->save)(['difficulty' => ['normal', 'hard']])->assertOk()->assertJsonPath('restart', false);
    expect($this->world->commands)->toBe([
        'execute in minecraft:overworld run difficulty hard',
        'execute in minecraft:the_nether run difficulty hard',
        'execute in minecraft:the_end run difficulty hard',
    ])->and($this->world->files['server.properties'])->toContain("\ndifficulty=hard\n");

    ($this->save)(['pvp' => ['true', 'false']])->assertOk()->assertJsonPath('restart', true);
    expect($this->world->commands)->toHaveCount(3);
});

test('other software takes the difficulty from the file when it starts', function (): void {
    $this->world->state = ['state' => 'running', 'utilization' => ['uptime' => 60_000]];
    expect(($this->fields)()['difficulty']['help'])->toBeNull();
    ($this->save)(['difficulty' => ['easy', 'hard']])->assertOk()->assertJsonPath('restart', true);
    expect($this->world->commands)->toBe([]);
});

test('settings need their own permission', function (): void {
    [$other, $server] = $this->generateTestAccount(['ext.quarry.view', 'ext.quarry.content']);
    [$allowed, $theirs] = $this->generateTestAccount(['ext.quarry.settings']);
    useEgg($server, 'Fabric');
    useEgg($theirs, 'Fabric');
    $url = fn ($server, string $end): string => "/api/client/servers/{$server->uuid}/extensions/quarry/{$end}";

    $this->actingAs($other);
    $this->getJson($url($server, 'settings'))->assertForbidden();
    $this->putJson($url($server, 'settings'))->assertForbidden();
    $this->getJson($url($server, 'players'))->assertForbidden();
    $this->postJson($url($server, 'players/whitelist'))->assertForbidden();
    $this->deleteJson($url($server, 'players/whitelist'))->assertForbidden();

    $this->actingAs($allowed);
    $this->getJson($url($theirs, 'settings'))->assertOk();
    // The tab asks this first to know whether to show itself.
    $this->getJson($url($theirs, 'platform'))->assertOk();
    $this->getJson($url($theirs, 'content'))->assertForbidden();
});
