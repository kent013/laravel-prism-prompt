<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Kent013\PrismPrompt\Prompt;
use Kent013\PrismPrompt\Providers\Anthropic\MessagesRequestBuilder;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;

/**
 * Text-mode prompt bound to one of the reasoning effort fixtures.
 *
 * @extends Prompt<array<string, mixed>>
 */
class ReasoningEffortTextPrompt extends Prompt
{
    public function __construct(
        public readonly string $fixture,
        public readonly string $name = 'Bob',
        ?string $overrideEffort = null,
    ) {
        parent::__construct();

        if ($overrideEffort !== null) {
            $this->metadata['reasoning_effort'] = $overrideEffort;
        }
    }

    protected function getTemplatePath(): string
    {
        return __DIR__.'/../fixtures/prompts/common/'.$this->fixture.'.yaml';
    }

    /**
     * @return array<string, mixed>
     */
    protected function parseResponse(string $responseText): array
    {
        return $this->extractJson($responseText);
    }
}

/**
 * Structured-mode variant of the same fixtures.
 */
class ReasoningEffortStructuredPrompt extends ReasoningEffortTextPrompt
{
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
     * @param  array<string, mixed>  $data
     *
     * @return array<string, mixed>
     */
    protected function parseStructured(array $data): array
    {
        return $data;
    }
}

/**
 * @return array<string, mixed>
 */
function reasoningEffortOpenAiBody(): array
{
    return [
        'id' => 'resp_1',
        'object' => 'response',
        'status' => 'completed',
        'model' => 'test-model',
        'output' => [[
            'id' => 'msg_1',
            'type' => 'message',
            'status' => 'completed',
            'role' => 'assistant',
            'content' => [['type' => 'output_text', 'text' => '{"greeting":"hi"}']],
        ]],
        'usage' => [
            'input_tokens' => 10,
            'output_tokens' => 20,
            'output_tokens_details' => ['reasoning_tokens' => 5],
            'input_tokens_details' => ['cached_tokens' => 0],
        ],
    ];
}

/**
 * @return array<string, mixed>
 */
function reasoningEffortAnthropicBody(): array
{
    return [
        'id' => 'msg_1',
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-test',
        'content' => [['type' => 'text', 'text' => '{"greeting":"hi"}']],
        'stop_reason' => 'end_turn',
        'stop_sequence' => null,
        'usage' => ['input_tokens' => 10, 'output_tokens' => 20],
    ];
}

beforeEach(function (): void {
    config([
        'prism.providers.openai.api_key' => 'test-key',
        'prism.providers.anthropic.api_key' => 'test-key',
        'prism-prompt.provider_options' => ['openai' => ['store' => false]],
        'prism-prompt-pricing.unknown_model_behavior' => 'zero',
    ]);
});

it('sends the OpenAI reasoning effort together with the configured store option', function (string $class): void {
    Http::fake(['api.openai.com/*' => Http::response(reasoningEffortOpenAiBody())]);

    (new $class('openai_reasoning_effort'))->executeSync();

    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $r): bool => str_contains($r->url(), '/responses')
        && ($r->data()['reasoning'] ?? null) === ['effort' => 'high']
        && array_key_exists('store', $r->data())
        && $r->data()['store'] === false);
})->with([
    'text' => ReasoningEffortTextPrompt::class,
    'structured' => ReasoningEffortStructuredPrompt::class,
]);

it('sends the Anthropic effort as output_config.effort on a text request', function (): void {
    Http::fake(['api.anthropic.com/*' => Http::response(reasoningEffortAnthropicBody())]);

    (new ReasoningEffortTextPrompt('anthropic_effort'))->executeSync();

    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $r): bool => ($r->data()['output_config'] ?? null) === ['effort' => 'low']);
});

it('places the Anthropic effort next to the structured output format', function (): void {
    Http::fake(['api.anthropic.com/*' => Http::response(reasoningEffortAnthropicBody())]);

    (new ReasoningEffortStructuredPrompt('anthropic_effort'))->executeSync();

    Http::assertSentCount(1);
    Http::assertSent(function (HttpRequest $r): bool {
        $outputConfig = $r->data()['output_config'] ?? [];

        return is_array($outputConfig)
            && ($outputConfig['effort'] ?? null) === 'low'
            && ($outputConfig['format']['type'] ?? null) === 'json_schema';
    });
});

it('sends no reasoning effort when the YAML declares none', function (): void {
    Http::fake(['api.openai.com/*' => Http::response(reasoningEffortOpenAiBody())]);

    (new ReasoningEffortTextPrompt('openai_options'))->executeSync();
    (new ReasoningEffortStructuredPrompt('openai_options'))->executeSync();

    Http::assertSentCount(2);
    Http::assertNotSent(fn (HttpRequest $r): bool => array_key_exists('reasoning', $r->data()));
});

it('sends no output_config.effort to Anthropic when the YAML declares none', function (): void {
    Http::fake(['api.anthropic.com/*' => Http::response(reasoningEffortAnthropicBody())]);

    $prompt = new ReasoningEffortTextPrompt('anthropic_effort');
    (fn () => $this->metadata = array_diff_key($this->metadata, ['effort' => true]))->call($prompt);
    $prompt->executeSync();

    Http::assertSentCount(1);
    Http::assertNotSent(fn (HttpRequest $r): bool => array_key_exists('output_config', $r->data()));
});

it('rejects an effort declaration that does not fit the provider before any request', function (string $fixture, ?string $override, string $message): void {
    Http::fake();

    expect(fn () => (new ReasoningEffortTextPrompt($fixture, overrideEffort: $override))->executeSync())
        ->toThrow(InvalidArgumentException::class, $message);

    Http::assertNothingSent();
})->with([
    'OpenAI key on an Anthropic prompt' => ['mismatched_effort', null, '"reasoning_effort", which is not the reasoning effort key of provider "anthropic"'],
    'OpenAI key on a Gemini prompt' => ['gemini_effort', 'high', '"reasoning_effort", which is not the reasoning effort key of provider "gemini" (use "effort")'],
    'effort key on a provider without effort support' => ['unsupported_effort', null, 'provider "mistral" does not support a reasoning effort'],
    'empty value' => ['openai_reasoning_effort', '', 'is not a non-empty string'],
]);

it('adds output_config.effort to the Anthropic batch request body', function (): void {
    $body = (new MessagesRequestBuilder('test-key'))->build(new ReasoningEffortTextPrompt('anthropic_effort'))['body'];

    expect($body['output_config'] ?? null)->toBe(['effort' => 'low']);
});

it('leaves the Anthropic batch request body unchanged without an effort declaration', function (): void {
    $prompt = new ReasoningEffortTextPrompt('anthropic_effort');
    (fn () => $this->metadata = array_diff_key($this->metadata, ['effort' => true]))->call($prompt);

    $body = (new MessagesRequestBuilder('test-key'))->build($prompt)['body'];

    expect($body)->not->toHaveKey('output_config');
});

it('rejects a mismatched key in the Anthropic batch request builder', function (): void {
    expect(fn () => (new MessagesRequestBuilder('test-key'))->build(new ReasoningEffortTextPrompt('mismatched_effort')))
        ->toThrow(InvalidArgumentException::class, 'not the reasoning effort key of provider "anthropic"');
});
