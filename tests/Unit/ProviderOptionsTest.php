<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Kent013\PrismPrompt\Pricing\LlmPricingService;
use Kent013\PrismPrompt\Prompt;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;

/**
 * Text-mode prompt that resolves to the OpenAI fixture.
 *
 * @extends Prompt<array<string, mixed>>
 */
class ProviderOptionsTextPrompt extends Prompt
{
    public function __construct(public readonly string $name)
    {
        parent::__construct();
    }

    protected function getTemplatePath(): string
    {
        return __DIR__.'/../fixtures/prompts/common/openai_options.yaml';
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
 * Structured-mode variant of the same fixture.
 */
class ProviderOptionsStructuredPrompt extends ProviderOptionsTextPrompt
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
function openAiResponsesBody(int $output = 100, int $reasoning = 40): array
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
            'output_tokens' => $output,
            'output_tokens_details' => ['reasoning_tokens' => $reasoning],
            'input_tokens_details' => ['cached_tokens' => 0],
        ],
    ];
}

beforeEach(function (): void {
    config([
        'prism.providers.openai.api_key' => 'test-key',
        'prism-prompt-pricing.unknown_model_behavior' => 'zero',
        'prism-prompt-pricing.models' => [
            'openai' => ['test-model' => ['input' => 1.00, 'output' => 10.00]],
            'anthropic' => ['claude-test' => ['input' => 1.00, 'output' => 10.00]],
        ],
    ]);
});

it('sends configured provider options on a text request', function (): void {
    config(['prism-prompt.provider_options' => ['openai' => ['store' => false]]]);
    Http::fake(['api.openai.com/*' => Http::response(openAiResponsesBody())]);

    (new ProviderOptionsTextPrompt('Bob'))->executeSync();

    Http::assertSent(fn (HttpRequest $r): bool => str_contains($r->url(), '/responses')
        && array_key_exists('store', $r->data())
        && $r->data()['store'] === false);
});

it('sends configured provider options on a structured request', function (): void {
    config(['prism-prompt.provider_options' => ['openai' => ['store' => false]]]);
    Http::fake(['api.openai.com/*' => Http::response(openAiResponsesBody())]);

    (new ProviderOptionsStructuredPrompt('Bob'))->executeSync();

    Http::assertSent(fn (HttpRequest $r): bool => str_contains($r->url(), '/responses')
        && array_key_exists('store', $r->data())
        && $r->data()['store'] === false);
});

it('does not add a store key when no provider options are configured', function (): void {
    config(['prism-prompt.provider_options' => []]);
    Http::fake(['api.openai.com/*' => Http::response(openAiResponsesBody())]);

    (new ProviderOptionsTextPrompt('Bob'))->executeSync();
    (new ProviderOptionsStructuredPrompt('Bob'))->executeSync();

    Http::assertSentCount(2);
    Http::assertNotSent(fn (HttpRequest $r): bool => array_key_exists('store', $r->data()));
});

it('does not apply another provider\'s options to the resolved provider', function (): void {
    config(['prism-prompt.provider_options' => ['anthropic' => ['store' => false]]]);
    Http::fake(['api.openai.com/*' => Http::response(openAiResponsesBody())]);

    (new ProviderOptionsTextPrompt('Bob'))->executeSync();

    Http::assertNotSent(fn (HttpRequest $r): bool => array_key_exists('store', $r->data()));
});

it('prices OpenAI output tokens once (reasoning is already part of output_tokens)', function (): void {
    $costs = [];
    Event::listen(
        Kent013\PrismPrompt\Events\PromptExecutionCompleted::class,
        function ($event) use (&$costs): void {
            $costs[] = ['cost' => $event->cost, 'thought' => $event->totalUsage->thoughtTokens];
        },
    );
    Http::fake(['api.openai.com/*' => Http::response(openAiResponsesBody(output: 100, reasoning: 40))]);

    (new ProviderOptionsTextPrompt('Bob'))->executeSync();

    expect($costs)->toHaveCount(1)
        ->and($costs[0]['thought'])->toBe(40)
        ->and($costs[0]['cost']->outputCostUsd)->toEqualWithDelta(100 * 10.00 / 1_000_000, 1e-12);
});

it('still prices thought tokens separately for other providers', function (): void {
    $result = app(LlmPricingService::class)->calculate('anthropic', 'claude-test', 0, 100, null, null, 40);

    expect($result->outputCostUsd)->toEqualWithDelta(140 * 10.00 / 1_000_000, 1e-12);
});
