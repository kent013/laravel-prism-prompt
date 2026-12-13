<?php

declare(strict_types=1);

namespace Kent013\PrismPrompt\Exceptions;

use Prism\Prism\Enums\FinishReason;

/**
 * The provider declined the request (finish reason `refusal`), whether or not any text came back.
 *
 * A {@see PromptFinishReasonException} (and so a PrismException): callers that already catch
 * either route a refusal into their existing failure handling. Thrown after
 * `PromptExecutionCompleted` is dispatched, like every other finish reason failure, so usage
 * and cost stay on the completed event. The message carries the prompt class only, never the
 * provider's response text.
 */
final class PromptRefusedException extends PromptFinishReasonException
{
    /**
     * @param  class-string  $promptClass
     */
    public function __construct(string $promptClass, string $provider = 'anthropic')
    {
        parent::__construct($promptClass, $provider, FinishReason::Refusal);
    }
}
