<?php

declare(strict_types=1);

// Fills the LOCAL dev panel with an admin, a node and two servers. Safe to run again.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! str_starts_with((string) config('app.url'), 'http://localhost')) {
    exit("This is not the local dev panel.\n");
}

if (! User::query()->where('username', 'dev')->exists()) {
    Artisan::call('p:user:make', ['--email' => 'dev@example.com', '--username' => 'dev', '--name-first' => 'Dev', '--name-last' => 'Admin', '--password' => 'quarry-dev-only', '--admin' => 1, '--no-interaction' => true]);
}
$user = User::query()->where('username', 'dev')->firstOrFail();

$location = Location::query()->firstOrCreate(['short' => 'dev'], ['long' => 'Local']);
$node = Node::query()->where('name', 'local')->first();
if ($node === null) {
    Artisan::call('p:node:make', ['--name' => 'local', '--description' => 'Local', '--locationId' => $location->id, '--fqdn' => 'wings', '--public' => 1, '--scheme' => 'http', '--proxy' => 0, '--maintenance' => 0, '--maxMemory' => 4096, '--overallocateMemory' => 0, '--maxDisk' => 20000, '--overallocateDisk' => 0, '--uploadSize' => 100, '--daemonListeningPort' => 8080, '--daemonSFTPPort' => 2022, '--daemonBase' => '/var/lib/pterodactyl/volumes', '--no-interaction' => true]);
    fwrite(STDERR, Artisan::output());
    $node = Node::query()->where('name', 'local')->firstOrFail();
}

$paper = Egg::query()->where('name', 'Paper')->firstOrFail();
$fabric = Egg::query()->where('name', 'Fabric')->first();
if ($fabric === null) {
    $fabric = $paper->replicate(['id', 'uuid']);
    $fabric->forceFill(['uuid' => (string) Illuminate\Support\Str::uuid(), 'name' => 'Fabric'])->save();
}

foreach ([['Fabric test', $fabric, 25601], ['Paper test', $paper, 25602]] as [$name, $egg, $port]) {
    $server = Server::query()->where('name', $name)->first();
    if ($server === null) {
        $allocation = Allocation::query()->where('port', $port)->first() ?? Allocation::query()->forceCreate(['node_id' => $node->id, 'ip' => '0.0.0.0', 'port' => $port]);
        $uuid = (string) Illuminate\Support\Str::uuid();
        $server = Server::query()->forceCreate(['uuid' => $uuid, 'uuidShort' => substr($uuid, 0, 8), 'node_id' => $node->id, 'name' => $name, 'description' => '', 'owner_id' => $user->id, 'memory' => 1024, 'swap' => 0, 'disk' => 4096, 'io' => 500, 'cpu' => 0, 'allocation_id' => $allocation->id, 'egg_id' => $egg->id, 'startup' => $egg->startup, 'image' => array_values($egg->docker_images)[0], 'backup_limit' => 2, 'database_limit' => 0, 'allocation_limit' => 0, 'installed_at' => now()]);
        $allocation->forceFill(['server_id' => $server->id])->save();
    }
    echo $name, ' ', $server->uuid, "\n";
}
echo 'node ', $node->id, "\n";
