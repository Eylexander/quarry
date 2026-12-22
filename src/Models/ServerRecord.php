<?php

declare(strict_types=1);

namespace Quarry\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;

/**
 * What was last known about a server.
 *
 * @property string $server_uuid
 * @property int $egg_id
 * @property string|null $software
 * @property string|null $minecraft
 * @property bool $manual the user named the version because nothing else could
 * @property CarbonInterface|null $changed_at when Quarry last changed the server's content
 */
final class ServerRecord extends Model
{
    public $incrementing = false;

    protected $table = 'quarry_servers';

    protected $primaryKey = 'server_uuid';

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = ['manual' => 'bool', 'egg_id' => 'int', 'changed_at' => 'datetime'];

    public static function markChanged(Server $server): void
    {
        $record = self::query()->firstOrNew(['server_uuid' => $server->uuid], ['egg_id' => $server->egg_id]);
        $record->changed_at = now();
        $record->save();
    }
}
