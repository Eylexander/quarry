<?php

declare(strict_types=1);

namespace Quarry\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What was last known about a server's software.
 *
 * @property string $server_uuid
 * @property int $egg_id
 * @property string|null $software
 * @property string|null $minecraft
 * @property bool $manual the user named the version because nothing else could
 */
final class ServerRecord extends Model
{
    public $incrementing = false;

    protected $table = 'quarry_servers';

    protected $primaryKey = 'server_uuid';

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = ['manual' => 'bool', 'egg_id' => 'int'];
}
