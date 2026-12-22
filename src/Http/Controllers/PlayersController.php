<?php

declare(strict_types=1);

namespace Quarry\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;
use Quarry\Content\ChangeLock;
use Quarry\Platform\PlatformDetector;
use Quarry\Players\PlayerList;
use Quarry\Players\PlayerLists;
use Quarry\Settings\ServerSettings;
use Quarry\Text;

final readonly class PlayersController
{
    public function __construct(
        private PlatformDetector $detector,
        private PlayerLists $lists,
        private ServerSettings $settings,
        private ChangeLock $lock,
    ) {}

    public function index(Request $request, Server $server): JsonResponse
    {
        $this->authorize($request, $server);

        return $this->payload($server);
    }

    public function add(Request $request, Server $server, string $list): JsonResponse
    {
        $this->authorize($request, $server);
        $list = PlayerList::tryFrom($list) ?? abort(404);

        // What passes here can end up in the console, where a line break starts another command.
        $input = $request->validate([
            'name' => ['required', 'string', function (string $attribute, mixed $value, callable $fail) use ($list): void {
                if (! is_string($value) || ! $list->accepts($value)) {
                    $fail($list === PlayerList::IpBans ? Text::get('errors.player_address') : Text::get('errors.player_name'));
                }
            }],
            'reason' => ['nullable', 'string', 'max:200', 'not_regex:/[\p{Cc}\p{Zl}\p{Zp}]/u'],
        ]);
        $this->lock->forRequest($server, fn () => $this->lists->add($server, $list, $input['name'], $list->hasReasons() ? $input['reason'] ?? null : null));

        return $this->payload($server);
    }

    public function remove(Request $request, Server $server, string $list): JsonResponse
    {
        $this->authorize($request, $server);
        $list = PlayerList::tryFrom($list) ?? abort(404);
        $input = $request->validate(['name' => ['required', 'string']]);
        $this->lock->forRequest($server, fn () => $this->lists->remove($server, $list, $input['name']));

        return $this->payload($server);
    }

    private function authorize(Request $request, Server $server): void
    {
        abort_unless($request->user()->can('ext.quarry.settings', $server), 403);
        $this->detector->supported($server);
    }

    private function payload(Server $server): JsonResponse
    {
        return new JsonResponse([
            'lists' => $this->lists->all($server),
            'whitelist_on' => $this->settings->read($server)?->get('white-list') === 'true',
        ]);
    }
}
