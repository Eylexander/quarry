<?php

declare(strict_types=1);

namespace Quarry\Sources;

use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final class SourceUnavailable extends HttpException
{
    public function __construct(Throwable $previous)
    {
        parent::__construct(502, 'Modrinth did not answer. Please try again in a moment.', $previous);
    }
}
