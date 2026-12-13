<?php

declare(strict_types=1);

namespace Kent013\PrismPrompt\Operation;

use Kent013\PrismPrompt\Operation\Contracts\ErrorRecorder;
use Throwable;

/**
 * Default {@see ErrorRecorder}: the exception message and `getTraceAsString()`, as before 0.24.0.
 */
final class VerbatimErrorRecorder implements ErrorRecorder
{
    public function message(Throwable $e): string
    {
        return $e->getMessage();
    }

    public function trace(Throwable $e): string
    {
        return $e->getTraceAsString();
    }
}
