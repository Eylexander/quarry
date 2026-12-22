<?php

declare(strict_types=1);

namespace Quarry\Modpacks;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/** A modpack that is broken, unsafe or not made for this kind of server. The message is shown to the user. */
final class PackUnusable extends UnprocessableEntityHttpException {}
