<?php

declare(strict_types=1);

namespace Kent013\PrismPrompt\Operation\Contracts;

use Throwable;

/**
 * What a failed operation writes down about its exception.
 *
 * {@see \Kent013\PrismPrompt\Operation\VerbatimErrorRecorder} (the default) keeps the
 * exception message and the call trace as they are. An application whose exception
 * messages can carry personal data binds its own implementation to shorten them.
 */
interface ErrorRecorder
{
    /**
     * The message stored in `last_error_message` / `error_message` and carried by the
     * `PromptJobFailed` and `PromptJobPhaseFailed` events.
     */
    public function message(Throwable $e): string;

    /**
     * The call trace stored in `error_trace` of the attempt row (null stores nothing).
     */
    public function trace(Throwable $e): ?string;
}
