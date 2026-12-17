<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Kent013\PrismPrompt\Events\PromptExecutionCompleted;
use Kent013\PrismPrompt\Events\PromptExecutionFailed;
use Kent013\PrismPrompt\Exceptions\PromptFinishReasonException;
use Kent013\PrismPrompt\Exceptions\PromptRefusedException;
use Kent013\PrismPrompt\Prompt;
use Kent013\PrismPrompt\Providers\Anthropic\MessagesRequestBuilder;
use Kent013\PrismPrompt\Values\CacheType;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Testing\StructuredResponseFake;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\ValueObjects\Usage;

/**
 * v0.23.0: thinking effort (adaptive thinking) and refusal handling.
 */
class EffortTextPrompt extends Prompt
{
    public function __construct(
        public readonly string $userName = 'Alice',
        public readonly string $name = 'Bob',
        private readonly string $fixturePath = __DIR__.'/../fixtures/prompts/common/greeting.yaml',
        ?string $effort = null,
    ) {
        parent::__construct();
        $this->effort = $effort;
    }

    protected function getTemplatePath(): string
    {
        return $this->fixturePath;
    }

    protected function parseResponse(string $responseText): string
    {
        return $responseText;
    }

    /**
     * @return array<string, mixed>
     */
    public function optionsForTest(string $provider): array
    {
        return $this->resolveProviderOptions($provider);
    }
}

/**
 * @extends Prompt<array<string, mixed>>
 */
class EffortStructuredPrompt extends Prompt
{
    public function __construct(public readonly string $name = 'taro')
    {
        parent::__construct();
    }

    protected function getTemplatePath(): string
    {
        return __DIR__.'/../fixtures/prompts/common/structured_test.yaml';
    }

    protected function getJsonSchema(): ?Schema
    {
        return new ObjectSchema(
            name: 'greeting',
            description: 'a greeting',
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

class EffortSectionsPrompt extends Prompt
{
    public function __construct(
        public readonly string $topic = 'seo',
        public readonly string $axis = 'useful',
    ) {
        parent::__construct();
    }

    protected function getTemplatePath(): string
    {
        return __DIR__.'/../fixtures/prompts/sections_test.yaml';
    }

    protected function parseResponse(string $responseText): string
    {
        return $responseText;
    }
}

function effortTextOk(): TextResponseFake
{
    return TextResponseFake::make()->withText('hello')->withUsage(new Usage(5, 10))->withFinishReason(FinishReason::Stop);
}

afterEach(function (): void {
    config()->set('prism-prompt.default_effort', null);
});

it('effort source order: class property > YAML > config default (anthropic)', function (): void {
    $yaml = __DIR__.'/../fixtures/prompts/common/with-effort.yaml';
    $plain = __DIR__.'/../fixtures/prompts/common/greeting.yaml';

    config()->set('prism-prompt.default_effort', 'low');

    expect((new EffortTextPrompt(fixturePath: $yaml, effort: 'high'))->optionsForTest('anthropic'))
        ->toBe(['effort' => 'high', 'thinking' => ['type' => 'adaptive']])
        ->and((new EffortTextPrompt(fixturePath: $yaml))->optionsForTest('anthropic'))
        ->toBe(['effort' => 'medium', 'thinking' => ['type' => 'adaptive']])
        ->and((new EffortTextPrompt(fixturePath: $plain))->optionsForTest('anthropic'))
        ->toBe(['effort' => 'low', 'thinking' => ['type' => 'adaptive']]);

    config()->set('prism-prompt.default_effort', null);
    expect((new EffortTextPrompt(fixturePath: $plain))->optionsForTest('anthropic'))->toBe([])
        ->and((new EffortTextPrompt(fixturePath: $yaml))->optionsForTest('anthropic'))->toBe(['effort' => 'medium'])
        ->and((new EffortTextPrompt(fixturePath: $plain, effort: 'high'))->optionsForTest('anthropic'))->toBe(['effort' => 'high']);
});

it('treats an empty effort and an empty default_effort as unset, and rejects invalid values', function (): void {
    config()->set('prism-prompt.default_effort', '');
    expect((new EffortTextPrompt(effort: ''))->optionsForTest('anthropic'))->toBe([]);

    config()->set('prism-prompt.default_effort', 5);
    expect(fn () => (new EffortTextPrompt)->optionsForTest('anthropic'))
        ->toThrow(InvalidArgumentException::class, 'default_effort');

    config()->set('prism-prompt.default_effort', null);
    $invalid = __DIR__.'/../fixtures/prompts/common/with-invalid-effort.yaml';
    expect(fn () => (new EffortTextPrompt(fixturePath: $invalid))->optionsForTest('anthropic'))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects the class property effort for a provider without effort support', function (): void {
    expect(fn () => (new EffortTextPrompt(effort: 'high'))->optionsForTest('mistral'))
        ->toThrow(InvalidArgumentException::class, 'does not support a reasoning effort');
});

it('turns the class property effort of a gemini prompt into thinkingLevel', function (): void {
    expect((new EffortTextPrompt(effort: 'high'))->optionsForTest('gemini'))->toBe(['thinkingLevel' => 'high']);
});

it('still rejects a YAML effort key that does not fit the provider when the class property wins', function (): void {
    $mismatched = __DIR__.'/../fixtures/prompts/common/mismatched_effort.yaml';

    expect(fn () => (new EffortTextPrompt(fixturePath: $mismatched, effort: 'high'))->optionsForTest('anthropic'))
        ->toThrow(InvalidArgumentException::class, 'not the reasoning effort key of provider "anthropic"');
});

it('(1) default_effort plus YAML effort sends thinking adaptive with the YAML value to anthropic', function (): void {
    config()->set('prism-prompt.default_effort', 'low');
    $fake = Prism::fake([effortTextOk()]);

    (new EffortTextPrompt(fixturePath: __DIR__.'/../fixtures/prompts/common/with-effort.yaml'))->executeSync();

    $fake->assertRequest(function (array $requests): void {
        expect($requests[0]->providerOptions('thinking'))->toBe(['type' => 'adaptive'])
            ->and($requests[0]->providerOptions('effort'))->toBe('medium');
    });
});

it('(2) default_effort alone adds nothing for openai', function (): void {
    config()->set('prism-prompt.default_effort', 'low');

    expect((new EffortTextPrompt)->optionsForTest('openai'))->toBe([]);
});

it('(3) default_effort merges with config provider_options.anthropic, the declaration winning', function (): void {
    config()->set('prism-prompt.default_effort', 'low');
    config()->set('prism-prompt.provider_options', ['anthropic' => ['effort' => 'max', 'foo' => 'bar']]);

    expect((new EffortTextPrompt)->optionsForTest('anthropic'))
        ->toBe(['effort' => 'low', 'foo' => 'bar', 'thinking' => ['type' => 'adaptive']]);

    config()->set('prism-prompt.provider_options', []);
});

it('(4) a PromptPool batch body carries neither thinking nor output_config with default_effort and no YAML effort', function (): void {
    config()->set('prism-prompt.default_effort', 'low');

    $body = (new MessagesRequestBuilder('test-key'))->build(new EffortTextPrompt)['body'];

    expect($body)->not->toHaveKey('thinking')
        ->and($body)->not->toHaveKey('output_config');
});

it('sends no thinking or effort provider options when effort is unset (request unchanged)', function (): void {
    $fake = Prism::fake([effortTextOk()]);

    (new EffortTextPrompt)->executeSync();

    $fake->assertRequest(function (array $requests): void {
        expect($requests)->toHaveCount(1)
            ->and($requests[0]->providerOptions('thinking'))->toBeNull()
            ->and($requests[0]->providerOptions('effort'))->toBeNull();
    });
});

it('sends adaptive thinking and the effort on the text path', function (): void {
    config()->set('prism-prompt.default_effort', 'low');
    $fake = Prism::fake([effortTextOk()]);

    (new EffortTextPrompt)->executeSync();

    $fake->assertRequest(function (array $requests): void {
        expect($requests[0]->providerOptions('thinking'))->toBe(['type' => 'adaptive'])
            ->and($requests[0]->providerOptions('effort'))->toBe('low');
    });
});

it('sends adaptive thinking and the effort on the structured path', function (): void {
    config()->set('prism-prompt.default_effort', 'low');
    $fake = Prism::fake([
        StructuredResponseFake::make()->withStructured(['greeting' => 'hi'])->withUsage(new Usage(5, 10))->withFinishReason(FinishReason::Stop),
    ]);

    (new EffortStructuredPrompt)->executeSync();

    $fake->assertRequest(function (array $requests): void {
        expect($requests[0]->providerOptions('thinking'))->toBe(['type' => 'adaptive'])
            ->and($requests[0]->providerOptions('effort'))->toBe('low');
    });
});

it('keeps the message-level cache option alongside the request-level effort', function (): void {
    config()->set('prism-prompt.default_effort', 'low');
    $fake = Prism::fake([effortTextOk()]);

    $prompt = new EffortSectionsPrompt;
    $prompt->withCacheBreakpoints(['shared' => CacheType::Ephemeral]);
    $prompt->executeSync();

    $fake->assertRequest(function (array $requests): void {
        expect($requests[0]->providerOptions('effort'))->toBe('low')
            ->and($requests[0]->systemPrompts()[0]->providerOptions('cacheType'))->toBe('ephemeral');
    });
});

it('(5) an anthropic Refusal throws PromptRefusedException after one completed event and no failed event, even with text', function (): void {
    Event::fake([PromptExecutionCompleted::class, PromptExecutionFailed::class]);
    Prism::fake([
        TextResponseFake::make()->withText('I cannot help with that.')->withUsage(new Usage(5, 3))->withFinishReason(FinishReason::Refusal),
    ]);

    try {
        (new EffortTextPrompt)->executeSync();
        $this->fail('expected PromptRefusedException');
    } catch (PromptRefusedException $e) {
        expect($e)->toBeInstanceOf(PromptFinishReasonException::class)
            ->and($e)->toBeInstanceOf(PrismException::class)
            ->and($e->finishReason)->toBe(FinishReason::Refusal)
            ->and($e->getMessage())->not->toContain('I cannot help');
    }

    Event::assertDispatchedTimes(PromptExecutionCompleted::class, 1);
    Event::assertNotDispatched(PromptExecutionFailed::class);
});

it('keeps the one-argument PromptRefusedException construction', function (): void {
    $e = new PromptRefusedException(EffortTextPrompt::class);

    expect($e)->toBeInstanceOf(PromptFinishReasonException::class)
        ->and($e->provider)->toBe('anthropic')
        ->and($e->promptClass)->toBe(EffortTextPrompt::class);
});

it('(5) an openai Refusal still returns the response', function (): void {
    Prism::fake([
        TextResponseFake::make()->withText('no')->withUsage(new Usage(5, 3))->withFinishReason(FinishReason::Refusal),
    ]);

    $prompt = new EffortTextPrompt(fixturePath: __DIR__.'/../fixtures/prompts/common/openai_options.yaml');

    expect($prompt->executeSync())->toBe('no');
});

it('throws PromptRefusedException on a structured refusal', function (): void {
    Prism::fake([
        StructuredResponseFake::make()->withStructured([])->withUsage(new Usage(5, 0))->withFinishReason(FinishReason::Refusal),
    ]);

    expect(fn () => (new EffortStructuredPrompt)->executeSync())
        ->toThrow(PromptRefusedException::class);
});

it('(6) does not bill reasoning twice: Prism v0.102 counts thoughtTokens inside completionTokens', function (): void {
    Event::fake([PromptExecutionCompleted::class]);
    Prism::fake([
        TextResponseFake::make()->withText('hello')->withUsage(new Usage(promptTokens: 1000, completionTokens: 1000, thoughtTokens: 600))->withFinishReason(FinishReason::Stop),
    ]);

    (new EffortTextPrompt)->executeSync();

    $expected = app(Kent013\PrismPrompt\Pricing\LlmPricingService::class)->calculate(
        provider: 'anthropic',
        model: 'claude-sonnet-5-5',
        inputTokens: 1000,
        outputTokens: 1000,
    );

    $doubled = app(Kent013\PrismPrompt\Pricing\LlmPricingService::class)->calculate(
        provider: 'anthropic',
        model: 'claude-sonnet-5-5',
        inputTokens: 1000,
        outputTokens: 1000,
        thoughtTokens: 600,
    );
    expect($doubled->outputCostUsd)->toBeGreaterThan($expected->outputCostUsd);

    Event::assertDispatched(PromptExecutionCompleted::class, function (PromptExecutionCompleted $e) use ($expected): bool {
        return $e->cost !== null
            && $e->cost->outputCostUsd === $expected->outputCostUsd
            && $e->cost->totalCostUsd === $expected->totalCostUsd;
    });
});
