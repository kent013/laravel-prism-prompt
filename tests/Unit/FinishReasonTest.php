<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Kent013\PrismPrompt\Events\PromptExecutionCompleted;
use Kent013\PrismPrompt\Events\PromptExecutionFailed;
use Kent013\PrismPrompt\Exceptions\PromptFinishReasonException;
use Kent013\PrismPrompt\Prompt;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;

/**
 * Text-mode prompt bound to one of the common fixtures.
 *
 * @extends Prompt<string>
 */
class FinishReasonTextPrompt extends Prompt
{
    public function __construct(
        public readonly string $fixture,
        public readonly string $name = 'Bob',
    ) {
        parent::__construct();
    }

    protected function getTemplatePath(): string
    {
        return __DIR__.'/../fixtures/prompts/common/'.$this->fixture.'.yaml';
    }

    protected function parseResponse(string $responseText): string
    {
        return $responseText;
    }
}

/**
 * Structured-mode variant.
 *
 * @extends Prompt<array<string, mixed>>
 */
class FinishReasonStructuredPrompt extends Prompt
{
    public function __construct(
        public readonly string $fixture,
        public readonly string $name = 'Bob',
    ) {
        parent::__construct();
    }

    protected function getTemplatePath(): string
    {
        return __DIR__.'/../fixtures/prompts/common/'.$this->fixture.'.yaml';
    }

    protected function getJsonSchema(): ?Schema
    {
        return new ObjectSchema(
            name: 'user_info',
            description: 'a user info object',
            properties: [new StringSchema('greeting', 'a greeting message')],
            requiredFields: ['greeting'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function parseResponse(string $responseText): array
    {
        return $this->extractJson($responseText);
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @return array<string, mixed>
     */
    protected function parseStructured(array $data): array
    {
        return $data;
    }
}

const FINISH_REASON_SECRET_BODY = 'I cannot help with that request about Bob.';

/**
 * @return array<string, mixed>
 */
function finishReasonAnthropicBody(string $stopReason, string $text = '{"greeting":"hi"}'): array
{
    return [
        'id' => 'msg_'.$stopReason,
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-test',
        'content' => $text === '' ? [] : [['type' => 'text', 'text' => $text]],
        'stop_reason' => $stopReason,
        'stop_sequence' => null,
        'usage' => ['input_tokens' => 11, 'output_tokens' => 7],
    ];
}

beforeEach(function (): void {
    config([
        'prism.providers.anthropic.api_key' => 'test-key',
        'prism.providers.openai.api_key' => 'test-key',
        'prism-prompt.provider_options' => [],
        'prism-prompt-pricing.unknown_model_behavior' => 'zero',
    ]);
});

it('throws on an Anthropic refusal after the completed event, with no failed event', function (string $class): void {
    $completed = [];
    $failed = 0;
    Event::listen(PromptExecutionCompleted::class, function (PromptExecutionCompleted $e) use (&$completed): void {
        $completed[] = $e;
    });
    Event::listen(PromptExecutionFailed::class, function () use (&$failed): void {
        $failed++;
    });
    Http::fake(['api.anthropic.com/*' => Http::response(finishReasonAnthropicBody('refusal', FINISH_REASON_SECRET_BODY))]);

    $thrown = null;
    try {
        (new $class('anthropic_plain'))->executeSync();
    } catch (PromptFinishReasonException $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull()
        ->and($thrown->finishReason)->toBe(FinishReason::Refusal)
        ->and($thrown->provider)->toBe('anthropic')
        ->and($thrown->promptClass)->toBe($class)
        ->and($thrown->getCode())->toBe(0)
        ->and($thrown->getMessage())->not->toContain(FINISH_REASON_SECRET_BODY)
        ->and($completed)->toHaveCount(1)
        ->and($completed[0]->finishReason)->toBe(FinishReason::Refusal)
        ->and($completed[0]->totalUsage->promptTokens)->toBe(11)
        ->and($completed[0]->totalUsage->completionTokens)->toBe(7)
        ->and($failed)->toBe(0);
    Http::assertSentCount(1);
})->with([
    'text' => FinishReasonTextPrompt::class,
    'structured' => FinishReasonStructuredPrompt::class,
]);

it('throws Unknown for an unknown Anthropic stop reason', function (): void {
    Http::fake(['api.anthropic.com/*' => Http::response(finishReasonAnthropicBody('something_new'))]);

    expect(fn () => (new FinishReasonTextPrompt('anthropic_plain'))->executeSync())
        ->toThrow(fn (PromptFinishReasonException $e) => expect($e->finishReason)->toBe(FinishReason::Unknown));
});

it('throws Pause after one request when the prompt has no max_steps', function (): void {
    Http::fake(['api.anthropic.com/*' => Http::sequence()
        ->push(finishReasonAnthropicBody('pause_turn', 'searching'))
        ->push(finishReasonAnthropicBody('end_turn'))]);

    expect(fn () => (new FinishReasonTextPrompt('anthropic_plain'))->executeSync())
        ->toThrow(fn (PromptFinishReasonException $e) => expect($e->finishReason)->toBe(FinishReason::Pause));
    Http::assertSentCount(1);
});

it('resends a pause_turn within max_steps and returns the final step body', function (): void {
    Http::fake(['api.anthropic.com/*' => Http::sequence()
        ->push(finishReasonAnthropicBody('pause_turn', 'searching'))
        ->push(finishReasonAnthropicBody('end_turn', '{"greeting":"done"}'))]);

    $result = (new FinishReasonTextPrompt('anthropic_max_steps'))->executeSync();

    expect($result)->toBe('{"greeting":"done"}');
    Http::assertSentCount(2);
});

it('throws Pause when pause_turn uses up max_steps', function (): void {
    Http::fake(['api.anthropic.com/*' => Http::sequence()
        ->push(finishReasonAnthropicBody('pause_turn', 'searching'))
        ->push(finishReasonAnthropicBody('pause_turn', 'still searching'))
        ->push(finishReasonAnthropicBody('end_turn'))]);

    expect(fn () => (new FinishReasonTextPrompt('anthropic_max_steps'))->executeSync())
        ->toThrow(fn (PromptFinishReasonException $e) => expect($e->finishReason)->toBe(FinishReason::Pause));
    Http::assertSentCount(2);
});

it('returns the body for end_turn and max_tokens as before', function (string $stopReason): void {
    Http::fake(['api.anthropic.com/*' => Http::response(finishReasonAnthropicBody($stopReason))]);

    expect((new FinishReasonTextPrompt('anthropic_plain'))->executeSync())->toBe('{"greeting":"hi"}');
})->with(['end_turn', 'max_tokens']);

it('does not check the finish reason of OpenAI responses', function (): void {
    Http::fake(['api.openai.com/*' => Http::response([
        'id' => 'resp_1',
        'object' => 'response',
        'status' => 'completed',
        'model' => 'test-model',
        'output' => [[
            'id' => 'msg_1',
            'type' => 'message',
            'status' => 'completed',
            'role' => 'assistant',
            'content' => [['type' => 'output_text', 'text' => 'plain']],
        ]],
        'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
    ])]);

    expect((new FinishReasonTextPrompt('openai_options'))->executeSync())->toBe('plain');
});
