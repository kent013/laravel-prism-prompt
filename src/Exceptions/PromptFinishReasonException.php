<?php

declare(strict_types=1);

namespace Kent013\PrismPrompt\Exceptions;

use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;

/**
 * Thrown when a provider finished the final step of a prompt with a finish
 * reason that carries no usable answer (Anthropic refusal, unknown reason, or
 * a `pause_turn` left after the resends allowed by `max_steps`).
 *
 * Extends PrismException so callers that already classify Prism failures
 * handle it without changes. The message never contains the response body.
 */
final class PromptFinishReasonException extends PrismException
{
    public function __construct(
        public readonly string $promptClass,
        public readonly string $provider,
        public readonly FinishReason $finishReason,
    ) {
        parent::__construct(sprintf('%s finished %s with finish reason %s', $provider, $promptClass, $finishReason->value));
    }
}
