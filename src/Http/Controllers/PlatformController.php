<?php

declare(strict_types=1);

namespace Quarry\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;
use Quarry\Platform\EggReader;
use Quarry\Platform\PlatformDetector;

final readonly class PlatformController
{
    public function __construct(private PlatformDetector $detector) {}

    public function show(Request $request, Server $server): JsonResponse
    {
        abort_unless($request->user()->can('ext.quarry.view', $server), 403);

        return new JsonResponse($this->detector->detect($server)->payload());
    }

    public function update(Request $request, Server $server): JsonResponse
    {
        abort_unless($request->user()->can('ext.quarry.content', $server), 403);
        $input = $request->validate(['minecraft' => ['required', 'string', 'max:32', function (string $attribute, mixed $value, callable $fail): void {
            if (! is_string($value) || ! EggReader::isVersion($value)) {
                $fail('Enter a version such as 1.21.4.');
            }
        }]]);

        return new JsonResponse($this->detector->setMinecraft($server, $input['minecraft'])->payload());
    }
}
