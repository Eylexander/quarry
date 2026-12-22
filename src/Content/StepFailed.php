<?php

declare(strict_types=1);

namespace Quarry\Content;

use RuntimeException;

/** One step of a change cannot be done. The message is shown to the user. */
final class StepFailed extends RuntimeException {}
