<?php

declare(strict_types=1);

namespace Quarry\Models;

use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;
use Quarry\Sources\Version;
use Quarry\Text;

/**
 * The change being made to a server's content, or the last one that was made. Its position and
 * phase are saved after everything it does, so that another worker can pick it up at any point.
 *
 * @property string $server_uuid
 * @property int $user_id
 * @property string $status
 * @property list<array{title: string, enable?: string, version?: array<string, mixed>, icon?: string|null, pack?: array{backup: bool, removes?: bool, files: int, size: int}}> $steps a file to turn on, a version to install, or a modpack to install or remove, whose plan is in ServerPack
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

    /** @param list<array<string, mixed>> $steps */
    public static function begin(Server $server, int $userId, array $steps): self
    {
        return self::query()->updateOrCreate(['server_uuid' => $server->uuid], [
            'user_id' => $userId, 'status' => self::RUNNING, 'steps' => $steps,
            'position' => 0, 'phase' => 'start', 'state' => [], 'error' => null,
        ]);
    }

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
        $size = isset($step['version']) ? Version::fromModrinth($step['version'])->file['size'] ?? 0 : $step['pack']['size'] ?? 0;
        $seen = $this->state['seen'] ?? $this->state['bytes'] ?? 0;

        return [
            'status' => $this->status,
            'done' => $this->position,
            'total' => count($this->steps),
            'current' => $step['title'] ?? null,
            'percent' => $size > 0 ? min(100, intdiv(100 * $seen, $size)) : 0,
            'stage' => isset($step['pack']) ? $this->stage($step['pack']['files'], $step['pack']['removes'] ?? false) : null,
            'removes' => $step['pack']['removes'] ?? false,
            'error' => $this->error,
        ];
    }

    /** What is being done for a modpack, which is one long step. */
    private function stage(int $files, bool $removes): string
    {
        return match ($this->phase) {
            'start' => Text::get('messages.stages.start'),
            'saving' => Text::get('messages.stages.saving'),
            'undo' => Text::get('messages.stages.undo'),
            default => match (true) {
                $removes => Text::get('messages.stages.remove'),
                $this->phase === 'fetch' => Text::get('messages.stages.fetch', ['number' => min($files, ($this->state['done'] ?? 0) + 1), 'total' => $files]),
                $this->phase === 'unpack' => Text::get('messages.stages.unpack'),
                default => Text::get('messages.stages.move'),
            },
        };
    }
}
