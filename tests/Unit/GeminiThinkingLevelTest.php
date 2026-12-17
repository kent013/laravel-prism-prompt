<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Kent013\PrismPrompt\Events\PromptExecutionCompleted;
use Kent013\PrismPrompt\Pricing\LlmPricingService;
use Kent013\PrismPrompt\Prompt;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;

/**
 * v0.25.0: Gemini `thinkingLevel`. The HTTP layer is faked with fixed
 * responses so the real Prism Gemini handlers build the request body.
 *
 * @extends Prompt<string>
 */
class GeminiTextPrompt extends Prompt
{
    public function __construct(
        public readonly string $fixture = 'gemini_effort',
        public readonly string $name = 'Bob',
        ?string $effort = null,
    ) {
        parent::__construct();
        $this->effort = $effort;
    }

    protected function getTemplatePath(): string
    {
        return __DIR__.'/../fixtures/prompts/common/'.$this->fixture.'.yaml';
    }

    protected function parseResponse(string $responseText): string
    {
        return $responseText;
    }

    public function withoutYamlEffort(): static
    {
        $this->metadata = array_diff_key($this->metadata, ['effort' => true]);

        return $this;
    }
}

/**
 * @extends Prompt<array<string, mixed>>
 */
class GeminiStructuredPrompt extends Prompt
{
    public function __construct(public readonly string $name = 'Bob')
    {
        parent::__construct();
    }

    protected function getTemplatePath(): string
    {
        return __DIR__.'/../fixtures/prompts/common/gemini_effort.yaml';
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
     * @param  array<string, mixed>  $data
     *
     * @return array<string, mixed>
     */
    protected function parseStructured(array $data): array
    {
        return $data;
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
 * @param  array<int, array<string, mixed>>  $parts
 *
 * @return array<string, mixed>
 */
function geminiBody(array $parts, string $finishReason = 'STOP', int $thoughts = 0): array
{
    return [
        'candidates' => [[
            'content' => ['role' => 'model', 'parts' => $parts],
            'finishReason' => $finishReason,
        ]],
        'usageMetadata' => [
            'promptTokenCount' => 1000,
            'candidatesTokenCount' => 400,
            'thoughtsTokenCount' => $thoughts,
            'totalTokenCount' => 1400 + $thoughts,
        ],
        'modelVersion' => 'gemini-test',
    ];
}

/**
 * @return array<string, mixed>
 */
function geminiSentBody(HttpRequest $request): array
{
    return $request->data();
}

beforeEach(function (): void {
    config([
        'prism.providers.gemini.api_key' => 'test-key',
        'prism-prompt.provider_options' => [],
        'prism-prompt.default_effort' => null,
        'prism-prompt-pricing.unknown_model_behavior' => 'zero',
    ]);
});

it('sends thinkingLevel for a text request with the class property effort', function (): void {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(geminiBody([['text' => 'hi']]))]);

    $result = (new GeminiTextPrompt(effort: 'low'))->withoutYamlEffort()->executeSync();

    expect($result)->toBe('hi');
    Http::assertSentCount(1);
    Http::assertSent(function (HttpRequest $r): bool {
        $body = geminiSentBody($r);

        return str_contains($r->url(), ':generateContent')
            && data_get($body, 'generationConfig.thinkingConfig.thinkingLevel') === 'low'
            && data_get($body, 'generationConfig.maxOutputTokens') === 200
            && isset($body['system_instruction'])
            && count(data_get($body, 'system_instruction.parts', [])) === 1;
    });
});

it('sends thinkingLevel for a structured request and reads the JSON back', function (): void {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(geminiBody([['text' => '{"greeting":"hi"}']]))]);

    $result = (new GeminiStructuredPrompt)->executeSync();

    expect($result)->toBe(['greeting' => 'hi']);
    Http::assertSent(function (HttpRequest $r): bool {
        $body = geminiSentBody($r);

        return data_get($body, 'generationConfig.thinkingConfig.thinkingLevel') === 'low'
            && data_get($body, 'generationConfig.response_json_schema') !== null;
    });
});

it('carries the thought signature through a tool round trip', function (): void {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
        ->push(geminiBody([[
            'functionCall' => ['name' => 'fixture_search', 'args' => ['query' => 'abc']],
            'thoughtSignature' => 'sig-fixed-1',
        ]], 'STOP'))
        ->push(geminiBody([['text' => 'final answer']])),
    ]);

    $tool = (new Tool)
        ->as('fixture_search')
        ->for('search fixtures')
        ->withStringParameter('query', 'search query')
        ->using(fn (string $query): string => 'found '.$query);

    $result = (new GeminiTextPrompt)->withTools([$tool])->withMaxSteps(3)->executeSync();

    expect($result)->toBe('final answer');

    $sent = Http::recorded()->map(fn (array $pair): array => geminiSentBody($pair[0]))->values()->all();
    expect($sent)->toHaveCount(2)
        ->and(data_get($sent[0], 'tools.0.function_declarations.0.name'))->toBe('fixture_search');

    $modelTurns = array_values(array_filter(
        $sent[1]['contents'],
        fn (array $content): bool => ($content['role'] ?? null) === 'model',
    ));
    expect($modelTurns)->toHaveCount(1)
        ->and(data_get($modelTurns[0], 'parts.0.functionCall.name'))->toBe('fixture_search')
        ->and(data_get($modelTurns[0], 'parts.0.thoughtSignature'))->toBe('sig-fixed-1')
        ->and(json_encode($sent[1]['contents']))->toContain('functionResponse');
});

it('sends thinkingLevel declared as `effort` in the YAML', function (): void {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(geminiBody([['text' => 'hi']]))]);

    (new GeminiTextPrompt)->executeSync();

    Http::assertSent(fn (HttpRequest $r): bool => data_get(geminiSentBody($r), 'generationConfig.thinkingConfig.thinkingLevel') === 'low');
});

it('sends no thinkingConfig when a gemini prompt has no effort', function (): void {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(geminiBody([['text' => 'hi']]))]);

    (new GeminiTextPrompt)->withoutYamlEffort()->executeSync();

    Http::assertSent(fn (HttpRequest $r): bool => data_get(geminiSentBody($r), 'generationConfig.thinkingConfig') === null);
});

it('does not apply the config default_effort to gemini', function (): void {
    config(['prism-prompt.default_effort' => 'high']);
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(geminiBody([['text' => 'hi']]))]);

    (new GeminiTextPrompt)->withoutYamlEffort()->executeSync();

    Http::assertSent(fn (HttpRequest $r): bool => data_get(geminiSentBody($r), 'generationConfig.thinkingConfig') === null
        && ! str_contains(json_encode(geminiSentBody($r)), 'adaptive'));
});

it('counts thought tokens once in the output cost', function (): void {
    config([
        'prism-prompt-pricing.models' => ['gemini' => ['gemini-test' => ['input' => 1.00, 'output' => 10.00]]],
    ]);
    Event::fake([PromptExecutionCompleted::class]);
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(geminiBody([['text' => 'hi']], thoughts: 600))]);

    (new GeminiTextPrompt)->executeSync();

    $expected = app(LlmPricingService::class)->calculate(
        provider: 'gemini',
        model: 'gemini-test',
        inputTokens: 1000,
        outputTokens: 1000,
    );

    Event::assertDispatched(PromptExecutionCompleted::class, fn (PromptExecutionCompleted $e): bool => $e->cost !== null
        && $e->cost->outputCostUsd === $expected->outputCostUsd
        && $e->cost->totalCostUsd === $expected->totalCostUsd
        && $e->cost->outputCostUsd > 0.0);
});
