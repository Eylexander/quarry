<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Sleep;
use Pterodactyl\Tests\Integration\IntegrationTestCase;

require_once __DIR__.'/helpers.php';

uses(IntegrationTestCase::class, DatabaseTransactions::class);

const JEB = '853c80ef-3c37-49fd-aa49-938b674adae6';

beforeEach(function (): void {
    loadQuarry();
    Sleep::fake(syncWithCarbon: true);
    $this->travelTo('2026-12-22 17:42:28');
    $this->world = FakeWorld::start();
    [$this->user, $this->server] = $this->generateTestAccount();
    useEgg($this->server, 'Fabric');
    $this->url = "/api/client/servers/{$this->server->uuid}/extensions/quarry/players";
    $this->world->put('logs/latest.log', FABRIC_LOG);
    $this->world->put('server.properties', "online-mode=true\nop-permission-level=3\nwhite-list=false\n");
    $this->world->accounts = ['jeb_' => str_replace('-', '', JEB)];
    $this->actingAs($this->user);
    $this->json = fn (string $file): mixed => json_decode($this->world->files[$file], true, flags: JSON_THROW_ON_ERROR);
    $this->add = fn (string $list, array $input) => $this->postJson("{$this->url}/{$list}", $input);
    $this->remove = fn (string $list, string $name) => $this->deleteJson("{$this->url}/{$list}", ['name' => $name]);
    $this->run = function (): void {
        $this->world->state = ['state' => 'running', 'utilization' => ['uptime' => 1000]];
    };
});
afterEach(fn () => Carbon\Carbon::setTestNow());

test('the lists are read, and a file that is not there is an empty list', function (): void {
    $this->world->put('whitelist.json', '[{"uuid":"'.JEB.'","name":"jeb_"}]');
    $this->world->put('banned-players.json', '[{"uuid":"x","name":"Griefer","created":"2026-01-01 00:00:00 +0000","source":"Server","expires":"forever","reason":"lava"}]');
    $this->world->put('banned-ips.json', '[{"ip":"203.0.113.9","reason":"spam"}]');

    $this->getJson($this->url)->assertOk()->assertExactJson([
        'lists' => [
            'whitelist' => [['name' => 'jeb_', 'reason' => null]],
            'operators' => [],
            'bans' => [['name' => 'Griefer', 'reason' => 'lava']],
            'ip-bans' => [['name' => '203.0.113.9', 'reason' => 'spam']],
        ],
        'whitelist_on' => false,
    ]);
});

test('a stopped server gets its files changed as the game would', function (): void {
    ($this->add)('whitelist', ['name' => 'jeb_'])->assertOk()->assertJsonPath('lists.whitelist.0.name', 'jeb_');
    ($this->add)('operators', ['name' => 'jeb_'])->assertOk();
    ($this->add)('bans', ['name' => 'jeb_', 'reason' => 'too tall'])->assertOk();
    ($this->add)('ip-bans', ['name' => '203.0.113.9'])->assertOk();

    $ban = ['created' => '2026-12-22 17:42:28 +0000', 'source' => 'Server', 'expires' => 'forever'];
    expect(($this->json)('whitelist.json'))->toBe([['uuid' => JEB, 'name' => 'jeb_']])
        ->and(($this->json)('ops.json'))->toBe([['uuid' => JEB, 'name' => 'jeb_', 'level' => 3, 'bypassesPlayerLimit' => false]])
        ->and(($this->json)('banned-players.json'))->toBe([['uuid' => JEB, 'name' => 'jeb_', ...$ban, 'reason' => 'too tall']])
        ->and(($this->json)('banned-ips.json'))->toBe([['ip' => '203.0.113.9', ...$ban, 'reason' => 'Banned by an operator.']])
        ->and($this->world->commands)->toBe([]);

    ($this->remove)('operators', 'jeb_')->assertOk()->assertJsonPath('lists.operators', []);
    ($this->remove)('ip-bans', '203.0.113.9')->assertOk();
    expect($this->world->files['ops.json'])->toBe('[]')->and(($this->json)('banned-ips.json'))->toBe([]);
});

test('other entries keep everything they have', function (): void {
    $other = '{"uuid": "u-1", "name": "Other", "level": 2, "bypassesPlayerLimit": true, "note": {}}';
    $this->world->put('ops.json', "[{$other}]");
    ($this->add)('operators', ['name' => 'jeb_'])->assertOk();
    expect(json_encode(json_decode($this->world->files['ops.json'])[0]))->toBe(json_encode(json_decode($other)));
});

test('who is listed already is not added again', function (): void {
    $this->world->put('whitelist.json', '[{"uuid":"'.JEB.'","name":"jeb_"}]');
    ($this->add)('whitelist', ['name' => 'JEB_'])->assertOk();
    expect($this->world->changes)->toBe([]);
});

test('a running server is told by command', function (): void {
    ($this->run)();
    $this->world->onCommand = function (string $command): void {
        match ($command) {
            'whitelist add jeb_' => $this->world->put('whitelist.json', '[{"uuid":"'.JEB.'","name":"jeb_"}]'),
            'whitelist remove jeb_' => $this->world->put('whitelist.json', '[]'),
            'op jeb_' => $this->world->put('ops.json', '[{"name":"jeb_"}]'),
            'deop jeb_' => $this->world->put('ops.json', '[]'),
            'ban jeb_ too tall' => $this->world->put('banned-players.json', '[{"name":"jeb_"}]'),
            'pardon jeb_' => $this->world->put('banned-players.json', '[]'),
            'ban-ip 203.0.113.9' => $this->world->put('banned-ips.json', '[{"ip":"203.0.113.9"}]'),
            'pardon-ip 203.0.113.9' => $this->world->put('banned-ips.json', '[]'),
        };
    };
    foreach (['whitelist' => [], 'operators' => [], 'bans' => ['reason' => 'too tall']] as $list => $extra) {
        ($this->add)($list, ['name' => 'jeb_', ...$extra])->assertOk()->assertJsonPath("lists.{$list}.0.name", 'jeb_');
        ($this->remove)($list, 'jeb_')->assertOk()->assertJsonPath("lists.{$list}", []);
    }
    ($this->add)('ip-bans', ['name' => '203.0.113.9'])->assertOk();
    ($this->remove)('ip-bans', '203.0.113.9')->assertOk();
    expect($this->world->commands)->toHaveCount(8)->and($this->world->changes)->toBe([]);
});

test('a name the running server refuses is reported', function (): void {
    ($this->run)();
    $response = ($this->add)('whitelist', ['name' => 'nobody_here'])->assertUnprocessable();
    expect($response->json('errors.0.detail'))->toContain('nobody_here');
});

test('nothing but names reaches the console', function (string $list, array $input): void {
    ($this->run)();
    ($this->add)($list, $input)->assertUnprocessable();
    expect($this->world->commands)->toBe([]);
})->with([
    'a second command' => ['whitelist', ['name' => "jeb_\nop evil"]],
    'a space' => ['operators', ['name' => 'jeb_ evil']],
    'a selector' => ['operators', ['name' => '@a']],
    'too long' => ['whitelist', ['name' => str_repeat('a', 17)]],
    'empty' => ['whitelist', ['name' => '']],
    'a command in the reason' => ['bans', ['name' => 'jeb_', 'reason' => "bad\nop evil"]],
    'not an address' => ['ip-bans', ['name' => 'jeb_']],
]);

test('what is not listed cannot be removed', function (): void {
    ($this->remove)('whitelist', 'jeb_')->assertNotFound();
    ($this->run)();
    ($this->remove)('whitelist', "jeb_\nstop")->assertNotFound();
    expect($this->world->commands)->toBe([]);
    $this->postJson("{$this->url}/nonsense", ['name' => 'jeb_'])->assertNotFound();
});

test('nothing is changed while the server starts or stops', function (string $state): void {
    $this->world->state = ['state' => $state];
    ($this->add)('whitelist', ['name' => 'jeb_'])->assertStatus(409);
    expect($this->world->changes)->toBe([]);
})->with(['starting', 'stopping']);

test('a list that cannot be understood is not overwritten', function (string $contents): void {
    $this->world->put('whitelist.json', $contents);
    ($this->add)('whitelist', ['name' => 'jeb_'])->assertStatus(409);
    expect($this->world->files['whitelist.json'])->toBe($contents);
})->with(['[{"uuid":', '{"a":1}', '["jeb_"]']);

test('a broken list does not hide the others', function (): void {
    $this->world->put('whitelist.json', '[{');
    $this->world->put('ops.json', '[{"name":"jeb_"}]');
    $this->getJson($this->url)->assertOk()->assertJsonPath('lists.whitelist', null)->assertJsonPath('lists.operators.0.name', 'jeb_');
});

test('an account that does not exist is refused', function (): void {
    ($this->add)('whitelist', ['name' => 'nobody_here'])->assertUnprocessable();
    expect($this->world->changes)->toBe([]);
});

test('a server without account checks uses the id the game makes up', function (): void {
    $this->world->put('server.properties', 'online-mode=false');
    ($this->add)('whitelist', ['name' => 'Notch'])->assertOk();
    expect(($this->json)('whitelist.json')[0]['uuid'])->toBe('b50ad385-829d-3141-a216-7e7d7539ba7f');
});

test('behind a proxy that checks accounts, the real id is used', function (string $egg, string $log, string $path, string $config): void {
    useEgg($this->server, $egg);
    $this->world->put('logs/latest.log', $log);
    $this->world->put('server.properties', 'online-mode=false');
    $this->world->put($path, $config);
    ($this->add)('whitelist', ['name' => 'jeb_'])->assertOk();
    expect(($this->json)('whitelist.json')[0]['uuid'])->toBe(JEB);
})->with([
    'Paper with Velocity' => ['Paper', PAPER_LOG, 'config/paper-global.yml', "proxies:\n  velocity:\n    enabled: true\n    online-mode: true\n"],
    'Paper with BungeeCord' => ['Paper', PAPER_LOG, 'spigot.yml', "settings:\n  bungeecord: true\n"],
    'an older Paper with Velocity' => ['Paper', '[05:00:41] [Server thread/INFO]: This server is running Paper version git-Paper-388 (MC: 1.18.2) (Implementing API version 1.18.2-R0.1-SNAPSHOT) (Git: fc9ee65)', 'paper.yml', "settings:\n  velocity-support:\n    enabled: true\n    online-mode: true\n"],
    'Fabric with FabricProxy-Lite' => ['Fabric', FABRIC_LOG, 'config/FabricProxy-Lite.toml', 'secret = "x"'],
]);

test('without account checks, a player who was there before keeps their id', function (): void {
    $this->world->put('server.properties', 'online-mode=false');
    $this->world->put('usercache.json', '[{"name":".Bedrock","uuid":"00000000-0000-0000-0009-01f0000000aa","expiresOn":"x"}]');
    ($this->add)('whitelist', ['name' => '.bedrock'])->assertOk();
    expect(($this->json)('whitelist.json')[0])->toBe(['uuid' => '00000000-0000-0000-0009-01f0000000aa', 'name' => '.Bedrock']);
    ($this->add)('whitelist', ['name' => '.stranger'])->assertUnprocessable();
});
