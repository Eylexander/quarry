<?php

declare(strict_types=1);

namespace Quarry\Sources;

use Quarry\Text;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final class SourceUnavailable extends HttpException
{
    public function __construct(Throwable $previous, ?string $message = null)
    {
        parent::__construct(502, $message ?? Text::get('errors.modrinth_away'), $previous);
    }
}
