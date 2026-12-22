<?php

declare(strict_types=1);

namespace Quarry\Models;

use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Backup;
use Quarry\Sources\ModrinthSource;

/**
 * The modpack of a server, and the work to install one while that goes on.
 *
 * @property string $server_uuid
 * @property string|null $project_id null until one is installed
 * @property string|null $version_id
 * @property string|null $title
 * @property string|null $version
 * @property string|null $icon_url
 * @property array<string, array{size: int, sha512?: string, crc?: string}>|null $files what the pack put on the server, by path
 * @property array<string, mixed>|null $plan as PackPlanner makes it
 * @property array{at: int, backup: string|null, pack: array<string, mixed>|null}|null $undo when this pack was installed, the backup made for that, and the pack in that backup
 */
final class ServerPack extends Model
{
    public $incrementing = false;

    protected $table = 'quarry_packs';

    protected $primaryKey = 'server_uuid';

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = ['files' => 'array', 'plan' => 'array', 'undo' => 'array'];

    /** Notes that the pack in the plan is installed now. */
    public function installed(?string $backup): void
    {
        $old = $this->project_id === null ? null : $this->only(['project_id', 'version_id', 'title', 'version', 'icon_url', 'files']);
        $this->update([...$this->plan['pack'], 'files' => $this->plan['files'], 'plan' => null, 'undo' => ['at' => now()->getTimestamp(), 'backup' => $backup, 'pack' => $old]]);
    }

    /** Notes that the server has the files of a backup again. */
    public static function restored(Backup $backup): void
    {
        $pack = self::query()->find($backup->server->uuid);
        if ($pack?->undo === null || $backup->created_at->getTimestamp() > $pack->undo['at']) {
            return;
        }

        // From another, older backup it is not known which pack it has.
        $old = $pack->undo['backup'] === $backup->uuid ? $pack->undo['pack'] : null;
        $old === null ? $pack->delete() : $pack->update([...$old, 'plan' => null, 'undo' => null]);
    }

    /** @return array<string, mixed>|null */
    public static function payloadOf(string $serverUuid): ?array
    {
        // The other columns can be large, and this is asked for every second during an installation.
        $pack = self::query()->whereNotNull('project_id')->find($serverUuid, ['server_uuid', 'project_id', 'version_id', 'title', 'version', 'icon_url']);

        return $pack === null ? null : [
            'version_id' => $pack->version_id,
            'version' => $pack->version,
            'project' => ['id' => $pack->project_id, 'title' => $pack->title, 'icon' => $pack->icon_url, 'url' => ModrinthSource::projectUrl($pack->project_id)],
        ];
    }
}
