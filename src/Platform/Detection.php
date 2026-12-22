<?php

declare(strict_types=1);

namespace Quarry\Platform;

/** What one source (the server log or the egg) says a server runs. */
final readonly class Detection
{
    public function __construct(public string $software, public ?string $minecraft = null) {}
}
