<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Sleep;
use Pterodactyl\Tests\Integration\IntegrationTestCase;

require_once __DIR__.'/helpers.php';

uses(IntegrationTestCase::class, DatabaseTransactions::class);

test('users get their own language, also from what runs in the background', function (): void {
    loadQuarry();
    Sleep::fake(syncWithCarbon: true);
    $world = FakeWorld::start();
    [$user, $server] = $this->generateTestAccount();
    useEgg($server, 'Fabric');
    $url = "/api/client/servers/{$server->uuid}/extensions/quarry";
    $world->put('logs/latest.log', FABRIC_LOG);
    $world->put('server.properties', 'difficulty=easy');
    $this->actingAs($user)->withHeader('Accept-Language', 'de,fr-FR;q=0.9,en;q=0.8');

    expect($this->getJson("{$url}/settings")->assertOk()->getContent())->toContain('Difficult\u00e9');

    $world->backupsWork = false;
    $server->forceFill(['backup_limit' => 5])->save();
    config(['backups.throttles.period' => 0]);
    $world->pack('mypack', 'pack-1', [['mods/a.jar', 'a']]);
    $fingerprint = $this->postJson("{$url}/packs/plan", ['version' => 'pack-1'])->assertOk()->json('fingerprint');
    Illuminate\Support\Facades\Queue::fake();
    $this->postJson("{$url}/packs/apply", ['version' => 'pack-1', 'without_backup' => false, 'fingerprint' => $fingerprint])->assertAccepted();

    // The worker is a process of its own, which speaks the panel's language.
    app()->setLocale('en');
    app()->call([Illuminate\Support\Facades\Queue::pushed(Quarry\Jobs\ApplyChange::class)->first(), 'handle']);
    expect(app()->getLocale())->toBe('en')
        ->and(Quarry\Models\Change::query()->find($server->uuid)->error)->toBe('La sauvegarde a échoué. Rien n’a été modifié sur le serveur.');
});

test('the browser says which language, unless one other than English was chosen in the panel', function (string $chosen, ?string $browser, string $expected, string $cancel): void {
    loadQuarry();
    [$user] = $this->generateTestAccount();
    $user->forceFill(['language' => $chosen])->save();
    $this->actingAs($user)->withHeaders(['Accept-Language' => $browser ?? ''])->getJson('/api/client/extensions/quarry/texts')
        ->assertOk()->assertJsonPath('locale', $expected)->assertJsonPath('texts.cancel', $cancel);
})->with([
    'French browser' => ['en', 'fr-CA,fr;q=0.9,en;q=0.8', 'fr', 'Annuler'],
    'English browser that also reads French' => ['en', 'en-GB,en;q=0.9,fr;q=0.8', 'en', 'Cancel'],
    'a language Quarry does not have' => ['en', 'de', 'en', 'Cancel'],
    'no language' => ['en', null, 'en', 'Cancel'],
    'chosen in the panel' => ['fr', 'en', 'fr', 'Annuler'],
    'one Quarry does not have chosen in the panel' => ['de', 'fr', 'fr', 'Annuler'],
]);
