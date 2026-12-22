<?php

declare(strict_types=1);

namespace Quarry\Models;

use Illuminate\Database\Eloquent\Model;
use Quarry\Sources\Version;

/**
 * The change being made to a server's content, or the last one that was made. Its position and
 * phase are saved after everything it does, so that another worker can pick it up at any point.
 *
 * @property string $server_uuid
 * @property int $user_id
 * @property string $status
 * @property list<array{title: string, enable?: string, version?: array<string, mixed>, icon?: string|null}> $steps either a file to turn on or a version to install
 * @property int $position
 * @property string $phase
 * @property array<string, mixed> $state what the current step has to remember
 * @property string|null $error
 */
final class Change extends Model
{
    public const string RUNNING = 'running';

    public const string DONE = 'done';

    public const string FAILED = 'failed';

    /** A running change that nobody worked on for this long is picked up again. */
    private const int STALE_SECONDS = 30;

    public $incrementing = false;

    protected $table = 'quarry_changes';

    protected $primaryKey = 'server_uuid';

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = ['steps' => 'array', 'state' => 'array', 'position' => 'int', 'user_id' => 'int'];

    public function isRunning(): bool
    {
        return $this->status === self::RUNNING;
    }

    public function isStale(): bool
    {
        return $this->isRunning() && $this->updated_at->diffInSeconds(now()) > self::STALE_SECONDS;
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        $step = $this->steps[$this->position] ?? null;
        $size = isset($step['version']) ? Version::fromModrinth($step['version'])->file['size'] ?? 0 : 0;

        return [
            'status' => $this->status,
            'done' => $this->position,
            'total' => count($this->steps),
            'current' => $step['title'] ?? null,
            'percent' => $size > 0 ? min(100, intdiv(100 * ($this->state['seen'] ?? 0), $size)) : 0,
            'error' => $this->error,
        ];
    }
}
