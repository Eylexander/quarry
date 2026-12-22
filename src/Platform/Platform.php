<?php

declare(strict_types=1);

namespace Quarry\Platform;

/** What a server runs, as far as Quarry could find out. */
final readonly class Platform
{
    public function __construct(
        public ?Software $software,
        public ?string $minecraft = null,
        public bool $manual = false,
    ) {}

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return [
            'supported' => $this->software instanceof Software,
            'software' => $this->software?->value,
            'label' => $this->software?->label(),
            'minecraft' => $this->minecraft,
            'folder' => $this->software?->folder(),
            'manual' => $this->manual,
        ];
    }
}
