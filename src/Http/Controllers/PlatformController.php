<?php

declare(strict_types=1);

namespace Quarry\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;
use Quarry\Platform\EggReader;
use Quarry\Platform\PlatformDetector;
use Quarry\Text;

final readonly class PlatformController
{
    public function __construct(private PlatformDetector $detector) {}

    public function show(Request $request, Server $server): JsonResponse
    {
        // Both tabs ask this to know whether to show themselves.
        abort_unless($request->user()->can('ext.quarry.view', $server) || $request->user()->can('ext.quarry.settings', $server), 403);

        return new JsonResponse($this->detector->detect($server)->payload());
    }

    public function update(Request $request, Server $server): JsonResponse
    {
        abort_unless($request->user()->can('ext.quarry.content', $server), 403);
        $input = $request->validate(['minecraft' => ['required', 'string', 'max:32', function (string $attribute, mixed $value, callable $fail): void {
            if (! is_string($value) || ! EggReader::isVersion($value)) {
                $fail(Text::get('errors.version_invalid'));
            }
        }]]);

        return new JsonResponse($this->detector->setMinecraft($server, $input['minecraft'])->payload());
    }
}
