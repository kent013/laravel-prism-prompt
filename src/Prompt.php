<?php

declare(strict_types=1);

namespace Kent013\PrismPrompt;

use Composer\InstalledVersions;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use Kent013\PrismPrompt\Contracts\PromptInterface;
use Kent013\PrismPrompt\Events\PromptExecutionCompleted;
use Kent013\PrismPrompt\Events\PromptExecutionFailed;
use Kent013\PrismPrompt\Exceptions\InvalidCacheBreakpointException;
use Kent013\PrismPrompt\Exceptions\InvalidJsonResponseException;
use Kent013\PrismPrompt\Exceptions\PromptFinishReasonException;
use Kent013\PrismPrompt\Exceptions\PromptRefusedException;
use Kent013\PrismPrompt\Pricing\CostCalculation;
use Kent013\PrismPrompt\Pricing\LlmPricingService;
use Kent013\PrismPrompt\Testing\PromptFake;
use Kent013\PrismPrompt\Testing\TextResponseFake;
use Kent013\PrismPrompt\Traits\ResolvesProviderConfig;
use Kent013\PrismPrompt\Values\CacheType;
use Kent013\PrismPrompt\Values\PoolCallMeta;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ProviderTool;
use Prism\Prism\ValueObjects\Usage;
use React\Promise\PromiseInterface;
use RuntimeException;
use Throwable;
use Webmozart\Assert\Assert;

use function React\Async\async;

/**
 * Base class for LLM prompts (Mailable-like API)
 *
 * Settings priority (high to low):
 * - Class property
 * - YAML template
 * - Config default
 *
 * @template TResponse
 *
 * @implements PromptInterface<TResponse>
 */
abstract class Prompt implements PromptInterface
{
    use ResolvesProviderConfig;

    /**
     * Special cache-breakpoint key (v0.18.0): when flagged, provider request
     * builders emit the rendered `system_prompt` as a text-block array with
     * `cache_control: ephemeral` instead of a plain string, so the system
     * prompt participates in the provider's shared cache prefix.
     */
    public const CACHE_BREAKPOINT_SYSTEM = '__system';

    /**
     * Special cache-breakpoint key (v0.18.0): when flagged, provider request
     * builders put `cache_control: ephemeral` on the final block of the shared
     * prefix — the last image block when images exist, otherwise the last
     * regular section block. `post_sections` are appended after this boundary
     * and are intentionally excluded (they are the per-prompt suffix that must
     * stay outside the cache prefix).
     */
    public const CACHE_BREAKPOINT_PREFIX_END = '__prefix_end';

    /** @var list<string> */
    private const SPECIAL_CACHE_BREAKPOINT_KEYS = [
        self::CACHE_BREAKPOINT_SYSTEM,
        self::CACHE_BREAKPOINT_PREFIX_END,
    ];

    protected static ?PromptFake $fake = null;

    protected ?int $maxTokens = null;

    protected ?float $temperature = null;

    /**
     * Thinking effort for models with adaptive thinking (e.g. Claude Haiku 5.5)
     * and for Gemini's `thinkingLevel`.
     * Highest-priority source of the effort sent by {@see resolveProviderOptions()}.
     */
    protected ?string $effort = null;

    /** @var array<int, ProviderTool> */
    protected array $providerTools = [];

    /** @var array<int, Tool> */
    protected array $tools = [];

    protected ?int $maxSteps = null;

    /** @var array<string, mixed> */
    protected array $clientOptions = [];

    /** @var array<string, mixed> */
    protected array $templateVariables = [];

    /** @var array<string, mixed> */
    protected array $metadata_context = [];

    /** @var array<string, CacheType> */
    protected array $cacheBreakpoints = [];

    protected ?PoolCallMeta $poolCallMeta = null;

    public function __construct()
    {
        $this->loadMetadata();
    }

    /**
     * Capture provider call metadata observed while parsing a pooled / warmup
     * HTTP response. The pool path bypasses executePrism() (and thus the
     * PromptExecutionCompleted event), so callers retrieve this via
     * getPoolCallMeta() to record cost telemetry out-of-band.
     *
     * The package stores raw usage only — it does not compute cost.
     *
     * @param  array<string, mixed>|null  $usage
     *
     * @internal Intended for package-internal use by PromptPool.
     *           Not covered by SemVer backward-compatibility promises.
     */
    public function capturePoolCallMeta(?array $usage, ?string $model, ?string $requestId, string $rawBody): void
    {
        $this->poolCallMeta = new PoolCallMeta($usage, $model, $requestId, $rawBody);
    }

    /**
     * The metadata captured from the last pooled / warmup execution of this
     * prompt, or null when the prompt was never executed via PromptPool.
     */
    public function getPoolCallMeta(): ?PoolCallMeta
    {
        return $this->poolCallMeta;
    }

    /**
     * Create a TextPrompt instance from YAML template name
     *
     * @param  array<string, mixed>  $variables
     *
     * @return TextPrompt
     */
    public static function load(string $name, array $variables = []): self
    {
        $basePath = config('prism-prompt.prompts_path', resource_path('prompts'));
        Assert::string($basePath);

        $instance = new TextPrompt;
        $instance->templatePath = $basePath.'/'.$name.'.yaml';
        $instance->templateVariables = $variables;
        $instance->loadMetadata();

        return $instance;
    }

    /**
     * Start faking prompt executions for testing
     *
     * @param  array<int, TextResponseFake>  $responses
     */
    public static function fake(array $responses = []): PromptFake
    {
        static::$fake = new PromptFake($responses);

        return static::$fake;
    }

    /**
     * Install a custom PromptFake instance (typically a subclass with
     * specialized nextResponse() behaviour, e.g. for browser tests that
     * need a deterministic fake keyed by prompt class).
     *
     * This is the injection-point counterpart to fake() for cases where the
     * default sequence-based PromptFake is not sufficient.
     */
    public static function installFake(PromptFake $fake): void
    {
        static::$fake = $fake;
    }

    /**
     * Get the current fake instance
     */
    public static function getFake(): ?PromptFake
    {
        return static::$fake;
    }

    /**
     * Check if currently faking
     */
    public static function isFaking(): bool
    {
        return static::$fake !== null;
    }

    /**
     * Stop faking and restore normal behavior
     */
    public static function stopFaking(): void
    {
        static::$fake = null;
    }

    /**
     * Set provider tools (e.g. web_search)
     *
     * @param  array<int, ProviderTool>  $providerTools
     */
    public function withProviderTools(array $providerTools): static
    {
        $this->providerTools = $providerTools;

        return $this;
    }

    /**
     * Set custom function tools (Prism\Prism\Tool with closure handlers).
     *
     * Unlike provider tools, custom tools carry PHP closures and therefore
     * cannot be declared in YAML — the class property is the only source.
     *
     * @param  array<int, Tool>  $tools
     */
    public function withTools(array $tools): static
    {
        $this->tools = $tools;

        return $this;
    }

    /**
     * Set max steps for multi-step tool use
     */
    public function withMaxSteps(int $maxSteps): static
    {
        $this->maxSteps = $maxSteps;

        return $this;
    }

    /**
     * Set client options (e.g. timeout)
     *
     * @param  array<string, mixed>  $options
     */
    public function withClientOptions(array $options): static
    {
        $this->clientOptions = $options;

        return $this;
    }

    /**
     * Attach caller-side context metadata that flows through to events.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function withMetadata(array $metadata): static
    {
        $this->metadata_context = array_merge($this->metadata_context, $metadata);

        return $this;
    }

    /**
     * Mark YAML sections whose rendered content should be cached by the
     * provider (e.g. Anthropic prompt caching). Each key must be either a
     * section name under the YAML `sections:` map or one of the special keys
     * ({@see self::CACHE_BREAKPOINT_SYSTEM} / {@see self::CACHE_BREAKPOINT_PREFIX_END}).
     * Unknown names raise InvalidCacheBreakpointException so typos fail fast
     * rather than silently disabling caching. `post_sections` names are
     * rejected with a dedicated message: the post sections are the per-prompt
     * suffix and caching one would re-introduce a per-prompt cache write.
     *
     * @param  array<string, CacheType>  $sectionToCacheType
     */
    public function withCacheBreakpoints(array $sectionToCacheType): static
    {
        $sections = $this->metadata['sections'] ?? [];
        Assert::isArray($sections, 'YAML `sections` must be an associative array when using cache breakpoints');
        $postSections = $this->metadata['post_sections'] ?? [];
        Assert::isArray($postSections, 'YAML `post_sections` must be an associative array when using cache breakpoints');

        foreach ($sectionToCacheType as $sectionName => $cacheType) {
            Assert::string($sectionName, 'cache breakpoint section name must be a string');
            Assert::isInstanceOf($cacheType, CacheType::class);
            if (in_array($sectionName, self::SPECIAL_CACHE_BREAKPOINT_KEYS, true)) {
                continue;
            }
            if (array_key_exists($sectionName, $postSections)) {
                throw new InvalidCacheBreakpointException(
                    "post section '{$sectionName}' cannot carry a cache breakpoint (suffix must stay outside the cache prefix)"
                );
            }
            if (! array_key_exists($sectionName, $sections)) {
                throw new InvalidCacheBreakpointException(
                    "Section '{$sectionName}' is not defined under YAML `sections:` key"
                );
            }
        }

        $this->cacheBreakpoints = $sectionToCacheType;

        return $this;
    }

    /**
     * Get the configured cache breakpoints (section name → CacheType).
     *
     * @return array<string, CacheType>
     */
    public function getCacheBreakpoints(): array
    {
        return $this->cacheBreakpoints;
    }

    /**
     * Render each YAML `sections:` entry through Blade and return the map
     * of section name → rendered text. Returns an empty array when the YAML
     * does not declare `sections:`.
     *
     * @return array<string, string>
     */
    public function getRenderedSections(): array
    {
        $sections = $this->metadata['sections'] ?? [];
        if (! is_array($sections) || $sections === []) {
            return [];
        }

        $variables = $this->resolveTemplateVariables();
        $rendered = [];
        foreach ($sections as $name => $template) {
            Assert::string($name, 'YAML section names must be strings');
            Assert::string($template, "YAML section '{$name}' value must be a string");
            $rendered[$name] = Blade::render($template, $variables);
        }

        return $rendered;
    }

    /**
     * Render each YAML `post_sections:` entry through Blade and return the
     * map of post-section name → rendered text (declaration order preserved).
     * Post sections are appended by provider request builders *after* the
     * regular sections and image blocks — i.e. after the shared cache prefix
     * — so per-prompt suffix content (e.g. a per-axis checklist) does not
     * fragment the provider cache. Returns an empty array when the YAML does
     * not declare `post_sections:`.
     *
     * @return array<string, string>
     */
    public function getRenderedPostSections(): array
    {
        $postSections = $this->metadata['post_sections'] ?? [];
        if (! is_array($postSections) || $postSections === []) {
            return [];
        }

        $variables = $this->resolveTemplateVariables();
        $rendered = [];
        foreach ($postSections as $name => $template) {
            Assert::string($name, 'YAML post_section names must be strings');
            Assert::string($template, "YAML post_section '{$name}' value must be a string");
            $rendered[$name] = Blade::render($template, $variables);
        }

        return $rendered;
    }

    /**
     * Render the YAML `system_prompt:` field through Blade, or empty string
     * if the YAML does not define one. Convenience for callers that expect a
     * definite string (e.g. direct Messages API request builders).
     */
    public function getRenderedSystemPrompt(): string
    {
        return $this->renderSystemPrompt() ?? '';
    }

    /**
     * Paths to images (e.g. screenshots) that should be attached to the
     * request as image content blocks. Base implementation returns an empty
     * list — subclasses override when they support image inputs.
     *
     * @return list<string>
     */
    public function getImagePaths(): array
    {
        return [];
    }

    /**
     * Resolved client options (class property > YAML > empty), exposed for
     * direct Messages API request builders that need to forward them.
     *
     * @return array<string, mixed>
     */
    public function getClientOptions(): array
    {
        return $this->resolveClientOptions();
    }

    /**
     * Resolved model name (class property > YAML > config).
     */
    public function getModel(): string
    {
        return $this->resolveModel();
    }

    /**
     * Resolved max_tokens (class property > YAML > config).
     */
    public function getMaxTokens(): int
    {
        return $this->resolveMaxTokens();
    }

    /**
     * Render the YAML `prompt:` field (the user message body) through Blade.
     *
     * Public hook so that direct-HTTP request builders (e.g.
     * {@see PromptPool}) can retrieve the rendered body without reaching
     * into protected scope via reflection. Mirrors the output of the
     * internal render() call used by executePrism().
     *
     * @internal Intended for package-internal use by PromptPool and
     *           provider-specific request builders. Subclasses should
     *           continue overriding render() if they need to customise.
     *           Not covered by SemVer backward-compatibility promises.
     */
    public function renderUserPromptForPool(): string
    {
        return $this->render();
    }

    /**
     * Parse a response text into the subclass-specific DTO.
     *
     * Public hook counterpart to the protected parseResponse() for callers
     * that bypass executePrism()/executeSync() (e.g. {@see PromptPool}).
     * Delegates straight to the subclass implementation.
     *
     * @return TResponse
     *
     * @internal Intended for package-internal use by PromptPool and
     *           provider-specific request builders.
     *           Not covered by SemVer backward-compatibility promises.
     */
    public function parseResponseForPool(string $responseText): mixed
    {
        return $this->parseResponse($responseText);
    }

    /**
     * Anthropic `tools` / `tool_choice` config for the pool path. Return null
     * (default) to send no tools — byte-identical to the pre-tool-use body so
     * existing pool cache keys are unaffected. Subclasses that want forced
     * structured output via tool-use override this.
     *
     * @return array{tools: list<array<string, mixed>>, tool_choice: array<string, mixed>}|null
     */
    public function getPoolToolConfig(): ?array
    {
        return null;
    }

    /**
     * Build TResponse from a tool_use block's `input` (already valid JSON
     * decoded to an array) plus the full raw response body. The raw body is
     * passed so subclasses can retain it for response-gate / canary scanning
     * over every content block (text + tool_use), not just the tool input.
     *
     * Default delegates to the text path by re-encoding the input, so base
     * callers keep working. Subclasses override to consume the structured
     * input directly.
     *
     * @param  array<string, mixed>  $input
     *
     * @return TResponse
     *
     * @internal Intended for package-internal use by PromptPool.
     *           Not covered by SemVer backward-compatibility promises.
     */
    public function parseToolInputForPool(array $input, string $rawResponseBody): mixed
    {
        return $this->parseResponseForPool(
            json_encode($input, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Execute prompt asynchronously and return DTO
     *
     * @return PromiseInterface<TResponse>
     */
    public function execute(): PromiseInterface
    {
        return async(function (): mixed {
            $schema = $this->getJsonSchema();
            if ($schema instanceof Schema) {
                $data = $this->executePrismStructured($schema);

                return $this->parseStructured($data);
            }
            $responseText = $this->executePrism();

            return $this->parseResponse($responseText);
        })();
    }

    /**
     * Execute prompt synchronously and return DTO
     *
     * @return TResponse
     */
    public function executeSync(): mixed
    {
        $schema = $this->getJsonSchema();
        if ($schema instanceof Schema) {
            $data = $this->executePrismStructured($schema);

            return $this->parseStructured($data);
        }
        $responseText = $this->executePrism();

        return $this->parseResponse($responseText);
    }

    /**
     * Return a Prism Schema to enable structured-output mode (Prism::structured()).
     * Default null keeps the legacy text + extractJson() path.
     *
     * Subclasses that opt-in must also override parseStructured() to map the
     * decoded array into TResponse without round-tripping through json_encode.
     */
    protected function getJsonSchema(): ?Schema
    {
        return null;
    }

    /**
     * Parse the structured-output array into TResponse.
     *
     * Default implementation falls back to the legacy parseResponse path by
     * re-encoding the array as JSON. Subclasses that opt-in to structured
     * output should override this for direct array → DTO mapping.
     *
     * @param  array<string, mixed>  $data
     *
     * @return TResponse
     *
     * @throws JsonException
     */
    protected function parseStructured(array $data): mixed
    {
        return $this->parseResponse(json_encode($data, JSON_THROW_ON_ERROR));
    }

    /**
     * Parse response text into DTO (implement in each Prompt subclass)
     *
     * @return TResponse
     */
    abstract protected function parseResponse(string $responseText): mixed;

    /**
     * Extract JSON from LLM response
     *
     * @return array<string, mixed>
     *
     * @throws InvalidJsonResponseException
     */
    protected function extractJson(string $content): array
    {
        if (preg_match('/```json\s*(.*?)\s*```/s', $content, $matches)) {
            $json = $matches[1];
        } elseif (preg_match('/\{[\s\S]*\}/', $content, $matches)) {
            $json = $matches[0];
        } else {
            throw new InvalidJsonResponseException('No JSON found in response');
        }

        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            Assert::isArray($data);

            /** @var array<string, mixed> $data */
            return $data;
        } catch (JsonException $e) {
            Log::error('[PrismPrompt] JSON parse error', [
                'content_length' => strlen($content),
                'error' => $e->getMessage(),
            ]);

            throw new InvalidJsonResponseException(
                'Failed to parse JSON: '.$e->getMessage(),
                0,
                $e
            );
        }
    }

    /**
     * Render Blade template with variables (prompt field)
     */
    protected function render(): string
    {
        $promptTemplate = $this->metadata['prompt'] ?? '';
        Assert::stringNotEmpty($promptTemplate, 'Prompt template is empty in metadata');

        return Blade::render($promptTemplate, $this->resolveTemplateVariables());
    }

    /**
     * Render system_prompt field from YAML
     */
    protected function renderSystemPrompt(): ?string
    {
        $template = $this->metadata['system_prompt'] ?? null;
        if (! is_string($template) || $template === '') {
            return null;
        }

        return Blade::render($template, $this->resolveTemplateVariables());
    }

    /**
     * Resolve template variables for Blade rendering
     *
     * @return array<string, mixed>
     */
    protected function resolveTemplateVariables(): array
    {
        return $this->templateVariables !== [] ? $this->templateVariables : get_object_vars($this);
    }

    /**
     * Build message array for Prism
     *
     * Override this for complete control over the message structure.
     *
     * @return array<int, Message>
     */
    protected function buildMessages(): array
    {
        $messages = [];

        $system = $this->buildSystemMessage();
        if ($system !== null) {
            $messages[] = $system;
        }

        $messages = array_merge($messages, $this->buildConversationMessages());

        $this->validateMessages($messages);

        return $messages;
    }

    /**
     * Build system message from YAML system_prompt
     *
     * Override this to customize the system message.
     */
    protected function buildSystemMessage(): ?SystemMessage
    {
        $content = $this->renderSystemPrompt();

        return $content !== null ? new SystemMessage($content) : null;
    }

    /**
     * Build conversation messages (user/assistant)
     *
     * Override this to provide custom message structure (e.g. conversation history).
     *
     * @return array<int, Message>
     */
    protected function buildConversationMessages(): array
    {
        return [new UserMessage($this->render())];
    }

    /**
     * Validate message array constraints
     *
     * @param  array<int, Message>  $messages
     */
    protected function validateMessages(array $messages): void
    {
        if ($messages === []) {
            throw new RuntimeException('Messages array cannot be empty');
        }

        $last = end($messages);
        if (! $last instanceof UserMessage) {
            throw new InvalidArgumentException('Last message must be a UserMessage');
        }

        $systemCount = 0;
        $systemIndex = -1;
        foreach ($messages as $index => $msg) {
            if ($msg instanceof SystemMessage) {
                $systemCount++;
                $systemIndex = $index;
            }
        }

        if ($systemCount > 1) {
            throw new InvalidArgumentException('Multiple SystemMessages are not allowed');
        }

        if ($systemCount === 1 && $systemIndex !== 0) {
            throw new InvalidArgumentException('SystemMessage must be the first message');
        }
    }

    /**
     * Extract prompt template name from templatePath.
     */
    private function extractPromptTemplate(): ?string
    {
        if ($this->templatePath === '') {
            return null;
        }

        $basename = basename($this->templatePath, '.yaml');

        return $basename === '' ? null : $basename;
    }

    /**
     * YAML keys that declare the reasoning effort, per provider. Each provider
     * reads exactly one key; the other key is rejected so a prompt moved to a
     * different provider cannot silently lose its declared effort. Gemini
     * shares the Anthropic key `effort`.
     */
    private const REASONING_EFFORT_KEYS = [
        'openai' => 'reasoning_effort',
        'anthropic' => 'effort',
        'gemini' => 'effort',
    ];

    /**
     * Reasoning effort declared in the YAML for the resolved provider
     * (`reasoning_effort` for OpenAI, `effort` for Anthropic and Gemini), or
     * null when the YAML declares neither key.
     *
     * Which values a model accepts is not checked here; that is a per-model
     * fact owned by the application.
     *
     * @throws InvalidArgumentException when the YAML declares the key of
     *                                  another provider, declares a key for a
     *                                  provider without reasoning effort
     *                                  support, or the value is not a
     *                                  non-empty string
     */
    public function getReasoningEffort(string $provider): ?string
    {
        $expected = self::REASONING_EFFORT_KEYS[$provider] ?? null;
        $label = $this->extractPromptTemplate() ?? static::class;

        foreach (array_unique(self::REASONING_EFFORT_KEYS) as $key) {
            if ($key === $expected || ! array_key_exists($key, $this->metadata)) {
                continue;
            }

            throw new InvalidArgumentException($expected === null
                ? sprintf('Prompt "%s" declares "%s", but provider "%s" does not support a reasoning effort.', $label, $key, $provider)
                : sprintf('Prompt "%s" declares "%s", which is not the reasoning effort key of provider "%s" (use "%s").', $label, $key, $provider, $expected));
        }

        if ($expected === null || ! array_key_exists($expected, $this->metadata)) {
            return null;
        }

        $value = $this->metadata[$expected];
        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException(sprintf('Prompt "%s" declares "%s", but the value is not a non-empty string.', $label, $expected));
        }

        return $value;
    }

    /**
     * Reject an Anthropic final step that carries no usable answer.
     *
     * Passes Stop / Length / ToolCalls, the same set Prism 0.100 returned
     * without throwing. Refusal, Unknown and a Pause left after the resends
     * allowed by `max_steps` throw. Refusal throws the
     * {@see PromptRefusedException} subclass. Other providers are not checked
     * (OpenAI returned the body for unknown reasons before Prism 0.101 as well).
     *
     * @throws PromptFinishReasonException
     */
    protected function assertFinishedNormally(string $provider, FinishReason $finishReason): void
    {
        if ($provider !== 'anthropic') {
            return;
        }

        if (in_array($finishReason, [FinishReason::Stop, FinishReason::Length, FinishReason::ToolCalls], true)) {
            return;
        }

        if ($finishReason === FinishReason::Refusal) {
            throw new PromptRefusedException(static::class, $provider);
        }

        throw new PromptFinishReasonException(static::class, $provider, $finishReason);
    }

    /**
     * Provider options for the resolved provider: the configured defaults
     * (`prism-prompt.provider_options.{provider}`, e.g. `['store' => false]`
     * for OpenAI) with the resolved reasoning effort layered on top
     * (`['reasoning' => ['effort' => ...]]` for OpenAI, `['effort' => ...]`
     * for Anthropic, `['thinkingLevel' => ...]` for Gemini; the declaration
     * wins on the same key).
     *
     * Effort is the first of: (a) the class property `$effort`, (b) the YAML
     * key of the provider ({@see getReasoningEffort()}), (c) the config
     * `default_effort` (Anthropic only; null and empty string mean unset).
     * When the config `default_effort` has a value, Anthropic requests also
     * carry `thinking: adaptive`, whichever source the effort came from.
     *
     * Prism's `withProviderOptions()` replaces the whole array, so every
     * source is merged here and sent with a single call.
     *
     * The config is read as an array lookup (not a dotted key) so provider
     * names are never split on dots.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    protected function resolveProviderOptions(string $provider): array
    {
        $normalized = [];
        $all = config('prism-prompt.provider_options', []);
        $options = is_array($all) ? ($all[$provider] ?? []) : [];
        if (is_array($options)) {
            foreach ($options as $key => $value) {
                $normalized[(string) $key] = $value;
            }
        }

        $defaultEffort = null;
        if ($provider === 'anthropic') {
            $configEffort = config('prism-prompt.default_effort');
            if ($configEffort !== null && $configEffort !== '') {
                if (! is_string($configEffort)) {
                    throw new InvalidArgumentException('Config `prism-prompt.default_effort` must be a string or null');
                }
                $defaultEffort = $configEffort;
            }
        }

        $effort = $this->resolveEffort($provider, $defaultEffort);
        if ($effort === null) {
            return $normalized;
        }

        $declared = match ($provider) {
            'openai' => ['reasoning' => ['effort' => $effort]],
            'gemini' => ['thinkingLevel' => $effort],
            default => ['effort' => $effort],
        };

        if ($provider === 'anthropic' && $defaultEffort !== null) {
            $declared['thinking'] = ['type' => 'adaptive'];
        }

        return array_replace_recursive($normalized, $declared);
    }

    /**
     * Resolve the reasoning effort: class property, then YAML, then the
     * config default (already validated by the caller, Anthropic only).
     *
     * @throws InvalidArgumentException when the class property is set for a
     *                                  provider without reasoning effort support
     */
    private function resolveEffort(string $provider, ?string $defaultEffort): ?string
    {
        // The YAML declaration is validated even when the class property wins, so
        // a key that does not fit the provider is rejected whichever value is sent.
        $yamlEffort = $this->getReasoningEffort($provider);

        if ($this->effort !== null && $this->effort !== '') {
            if (! array_key_exists($provider, self::REASONING_EFFORT_KEYS)) {
                throw new InvalidArgumentException(sprintf('Prompt "%s" sets $effort, but provider "%s" does not support a reasoning effort.', $this->extractPromptTemplate() ?? static::class, $provider));
            }

            return $this->effort;
        }

        return $yamlEffort ?? $defaultEffort;
    }

    /**
     * Whether the installed Prism counts reasoning tokens inside `Usage::$completionTokens`.
     *
     * Prism v0.102.0 documents `thoughtTokens` as "the part of completionTokens the model
     * spent reasoning". When the version cannot be read, the current contract is assumed.
     */
    private static function completionIncludesThoughtTokens(): bool
    {
        $version = InstalledVersions::isInstalled('echolabsdev/prism')
            ? InstalledVersions::getVersion('echolabsdev/prism')
            : null;

        if ($version === null || ! is_numeric($version[0] ?? '') && ! str_starts_with($version, 'v')) {
            // Not installed through Composer, or a branch alias (dev-main): assume the current contract.
            return true;
        }

        return version_compare(ltrim($version, 'v'), '0.102.0', '>=');
    }

    /**
     * Resolve USD cost for the call, returning null if the service is
     * unavailable or pricing resolution throws unexpectedly.
     */
    private function computeCost(string $provider, string $model, Usage $usage, string $executionId): ?CostCalculation
    {
        if (! app()->bound(LlmPricingService::class)) {
            return null;
        }

        try {
            /** @var LlmPricingService $service */
            $service = app(LlmPricingService::class);

            return $service->calculate(
                provider: $provider,
                model: $model,
                inputTokens: $usage->promptTokens,
                outputTokens: $usage->completionTokens,
                cacheWriteInputTokens: $usage->cacheWriteInputTokens,
                cacheReadInputTokens: $usage->cacheReadInputTokens,
                // Prism v0.102+ counts reasoning inside completionTokens (thoughtTokens is a subset),
                // and OpenAI's `output_tokens` always includes reasoning tokens, so passing them
                // again as thought tokens would bill them twice. `$usage->thoughtTokens` itself
                // is left untouched on the usage object.
                thoughtTokens: $provider === 'openai' || self::completionIncludesThoughtTokens() ? null : $usage->thoughtTokens,
            );
        } catch (Throwable $e) {
            Log::error('Failed to compute LLM cost', [
                'execution_id' => $executionId,
                'provider' => $provider,
                'model' => $model,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Execute Prism LLM call
     */
    /**
     * cache breakpoint が設定されているとき、キャッシュ対象の安定プレフィックス
     * (system_prompt + breakpoint までの sections) を cache_control 付き SystemMessage に、
     * breakpoint 以降の可変 sections を UserMessage にまとめて返す。
     *
     * これにより単発実行経路 (Prism::text/structured) でも Anthropic prompt caching が効く
     * (従来は PromptPool 経由の MessagesRequestBuilder でしか cache_control が送られなかった)。
     * cache breakpoint が無い場合は buildMessages() を system / 非 system に振り分けるだけ。
     *
     * @param  array<int, Message>  $messages
     *
     * @return array{0: SystemMessage|null, 1: list<Message>}
     */
    protected function resolveSystemAndMessages(array $messages): array
    {
        // Special keys (`__system` / `__prefix_end`, v0.19.0) describe the
        // direct Messages API request shape used by PromptPool /
        // MessagesRequestBuilder. They carry no section-split semantics for
        // the single-shot Prism path, so exclude them here — otherwise a
        // special-keys-only prompt would be rebuilt into a section-derived
        // system/user pair (dropping images and post sections).
        $breakpoints = array_diff_key(
            $this->getCacheBreakpoints(),
            array_flip(self::SPECIAL_CACHE_BREAKPOINT_KEYS),
        );
        $sections = $this->getRenderedSections();

        if ($breakpoints !== [] && $sections !== []) {
            return $this->buildCachedSystemAndMessages($sections, $breakpoints);
        }

        $system = null;
        $nonSystem = [];
        foreach ($messages as $message) {
            if ($message instanceof SystemMessage) {
                $system = $message;
            } else {
                $nonSystem[] = $message;
            }
        }

        return [$system, $nonSystem];
    }

    /**
     * @param  array<string, string>  $sections
     * @param  array<string, CacheType>  $breakpoints
     *
     * @return array{0: SystemMessage, 1: list<Message>}
     */
    protected function buildCachedSystemAndMessages(array $sections, array $breakpoints): array
    {
        $names = array_keys($sections);
        $lastBreakpointIndex = -1;
        $cacheType = CacheType::Ephemeral;
        foreach ($names as $index => $name) {
            if (isset($breakpoints[$name])) {
                $lastBreakpointIndex = $index;
                $cacheType = $breakpoints[$name];
            }
        }

        $cachedParts = [];
        $volatileParts = [];
        foreach (array_values($sections) as $index => $text) {
            if ($index <= $lastBreakpointIndex) {
                $cachedParts[] = $text;
            } else {
                $volatileParts[] = $text;
            }
        }

        $systemBase = $this->renderSystemPrompt() ?? '';
        $cachedText = implode("\n\n", $cachedParts);
        $systemContent = $systemBase === ''
            ? $cachedText
            : rtrim($systemBase)."\n\n".$cachedText;

        $system = (new SystemMessage(trim($systemContent)))
            ->withProviderOptions(['cacheType' => $cacheType->value]);

        $volatileText = trim(implode("\n\n", $volatileParts));
        $messages = [new UserMessage($volatileText === '' ? '(no additional context)' : $volatileText)];

        return [$system, $messages];
    }

    protected function executePrism(): string
    {
        $messages = $this->buildMessages();
        $selected = $this->selectOptimalProvider();

        $provider = $selected['provider'];
        $model = $selected['model'];
        $config = $selected['config'];

        if (static::isFaking() && static::$fake !== null) {
            static::$fake->record(static::class, $messages, $provider, $model);
            $fakeResponse = static::$fake->nextResponse();

            return $fakeResponse->getText();
        }

        $executionId = (string) Str::uuid();
        $startTime = microtime(true);

        // Separate SystemMessage for Anthropic compatibility (cache breakpoint 対応込み)
        [$systemMessage, $nonSystemMessages] = $this->resolveSystemAndMessages($messages);

        $builder = Prism::text()
            ->using($provider, $model, $config)
            ->withMaxTokens($this->resolveMaxTokens());

        if ($systemMessage !== null) {
            $builder->withSystemPrompt($systemMessage);
        }

        if ($nonSystemMessages !== []) {
            $builder->withMessages($nonSystemMessages);
        }

        $resolvedProviderTools = $this->resolveProviderTools();
        if ($resolvedProviderTools !== []) {
            $builder->withProviderTools($resolvedProviderTools);
        }

        $resolvedTools = $this->resolveTools();
        if ($resolvedTools !== []) {
            $builder->withTools($resolvedTools);
        }

        $resolvedMaxSteps = $this->resolveMaxSteps();
        if ($resolvedMaxSteps !== null) {
            $builder->withMaxSteps($resolvedMaxSteps);
        }

        $resolvedClientOptions = $this->resolveClientOptions();
        if ($resolvedClientOptions !== []) {
            $builder->withClientOptions($resolvedClientOptions);
        }

        $resolvedProviderOptions = $this->resolveProviderOptions($provider);
        if ($resolvedProviderOptions !== []) {
            $builder->withProviderOptions($resolvedProviderOptions);
        }

        try {
            $result = $builder->asText();
            Assert::isInstanceOf($result, TextResponse::class);

            $durationMs = (microtime(true) - $startTime) * 1000;

            $cost = $this->computeCost($provider, $model, $result->usage, $executionId);

            try {
                event(new PromptExecutionCompleted(
                    executionId: $executionId,
                    promptClass: static::class,
                    promptTemplate: $this->extractPromptTemplate(),
                    provider: $provider,
                    model: $model,
                    finishReason: $result->finishReason,
                    stepCount: $result->steps->count(),
                    totalUsage: $result->usage,
                    durationMs: $durationMs,
                    requestId: $result->meta->id,
                    response: $result,
                    metadata: $this->metadata_context,
                    cost: $cost,
                ));
            } catch (Throwable $eventError) {
                Log::error('Failed to dispatch PromptExecutionCompleted event', [
                    'execution_id' => $executionId,
                    'error' => $eventError->getMessage(),
                ]);
            }

            $text = $result->text;
            $finishReason = $result->finishReason;
        } catch (Throwable $e) {
            $durationMs = (microtime(true) - $startTime) * 1000;

            try {
                event(new PromptExecutionFailed(
                    executionId: $executionId,
                    promptClass: static::class,
                    promptTemplate: $this->extractPromptTemplate(),
                    provider: $provider,
                    model: $model,
                    durationMs: $durationMs,
                    exception: $e,
                    metadata: $this->metadata_context,
                ));
            } catch (Throwable $eventError) {
                Log::error('Failed to dispatch PromptExecutionFailed event', [
                    'execution_id' => $executionId,
                    'original_error' => $e->getMessage(),
                    'dispatch_error' => $eventError->getMessage(),
                ]);
            }

            throw $e;
        }

        // Outside the try: the completed event (usage / cost) is already out,
        // and no failed event must follow it for the same execution.
        $this->assertFinishedNormally($provider, $finishReason);

        return $text;
    }

    /**
     * Execute Prism::structured() with the given schema and return the
     * decoded structured array. Mirrors executePrism() one-for-one for
     * builder configuration (system prompt / messages / provider tools /
     * custom tools / max steps / client options) and event emission semantics.
     *
     * @return array<string, mixed>
     */
    protected function executePrismStructured(Schema $schema): array
    {
        $messages = $this->buildMessages();
        $selected = $this->selectOptimalProvider();

        $provider = $selected['provider'];
        $model = $selected['model'];
        $config = $selected['config'];

        if (static::isFaking() && static::$fake !== null) {
            static::$fake->record(static::class, $messages, $provider, $model);

            return $this->normalizeFakeResponseToStructured(static::$fake->nextResponse());
        }

        $executionId = (string) Str::uuid();
        $startTime = microtime(true);

        [$systemMessage, $nonSystemMessages] = $this->resolveSystemAndMessages($messages);

        $builder = Prism::structured()
            ->withSchema($schema)
            ->using($provider, $model, $config)
            ->withMaxTokens($this->resolveMaxTokens());

        if ($systemMessage !== null) {
            $builder->withSystemPrompt($systemMessage);
        }

        if ($nonSystemMessages !== []) {
            $builder->withMessages($nonSystemMessages);
        }

        $resolvedProviderTools = $this->resolveProviderTools();
        if ($resolvedProviderTools !== []) {
            $builder->withProviderTools($resolvedProviderTools);
        }

        $resolvedTools = $this->resolveTools();
        if ($resolvedTools !== []) {
            $builder->withTools($resolvedTools);
        }

        $resolvedMaxSteps = $this->resolveMaxSteps();
        if ($resolvedMaxSteps !== null) {
            $builder->withMaxSteps($resolvedMaxSteps);
        }

        $resolvedClientOptions = $this->resolveClientOptions();
        if ($resolvedClientOptions !== []) {
            $builder->withClientOptions($resolvedClientOptions);
        }

        $resolvedProviderOptions = $this->resolveProviderOptions($provider);
        if ($resolvedProviderOptions !== []) {
            $builder->withProviderOptions($resolvedProviderOptions);
        }

        try {
            $result = $builder->asStructured();
            Assert::isInstanceOf($result, StructuredResponse::class);

            $durationMs = (microtime(true) - $startTime) * 1000;

            $cost = $this->computeCost($provider, $model, $result->usage, $executionId);

            try {
                event(new PromptExecutionCompleted(
                    executionId: $executionId,
                    promptClass: static::class,
                    promptTemplate: $this->extractPromptTemplate(),
                    provider: $provider,
                    model: $model,
                    finishReason: $result->finishReason,
                    stepCount: $result->steps->count(),
                    totalUsage: $result->usage,
                    durationMs: $durationMs,
                    requestId: $result->meta->id,
                    response: $result,
                    metadata: $this->metadata_context,
                    cost: $cost,
                ));
            } catch (Throwable $eventError) {
                Log::error('Failed to dispatch PromptExecutionCompleted event', [
                    'execution_id' => $executionId,
                    'error' => $eventError->getMessage(),
                ]);
            }

            $structured = $result->structured ?? [];
            Assert::isArray($structured);

            /** @var array<string, mixed> $structured */
            $finishReason = $result->finishReason;
        } catch (Throwable $e) {
            $durationMs = (microtime(true) - $startTime) * 1000;

            try {
                event(new PromptExecutionFailed(
                    executionId: $executionId,
                    promptClass: static::class,
                    promptTemplate: $this->extractPromptTemplate(),
                    provider: $provider,
                    model: $model,
                    durationMs: $durationMs,
                    exception: $e,
                    metadata: $this->metadata_context,
                ));
            } catch (Throwable $eventError) {
                Log::error('Failed to dispatch PromptExecutionFailed event', [
                    'execution_id' => $executionId,
                    'original_error' => $e->getMessage(),
                    'dispatch_error' => $eventError->getMessage(),
                ]);
            }

            throw $e;
        }

        $this->assertFinishedNormally($provider, $finishReason);

        return $structured;
    }

    /**
     * Decode a Prompt::fake TextResponseFake JSON text into a structured
     * array. Used by executePrismStructured() when Prompt::fake is the
     * active short-circuit (Prism::fake([StructuredResponseFake]) does not
     * pass through this normalizer — Prism returns the structured array
     * directly).
     *
     * @return array<string, mixed>
     */
    private function normalizeFakeResponseToStructured(TextResponseFake $fakeResponse): array
    {
        $text = $fakeResponse->getText();
        if ($text === '') {
            throw new InvalidJsonResponseException(
                'Prompt::fake TextResponseFake returned empty text for structured prompt; pass an explicit JSON object (e.g. "{}").'
            );
        }

        try {
            $decoded = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidJsonResponseException(
                'Failed to decode Prompt::fake TextResponseFake as JSON for structured prompt: '.$e->getMessage(),
                0,
                $e,
            );
        }

        if (! is_array($decoded)) {
            throw new InvalidJsonResponseException(
                'Structured prompt fake decoded to a non-object JSON value (got '.get_debug_type($decoded).'); expected JSON object.'
            );
        }

        if ($decoded !== [] && array_is_list($decoded)) {
            throw new InvalidJsonResponseException(
                'Structured prompt fake decoded to a list array; expected JSON object with string keys.'
            );
        }

        foreach (array_keys($decoded) as $key) {
            if (! is_string($key)) {
                throw new InvalidJsonResponseException(
                    'Structured prompt fake decoded array contains non-string key (got '.get_debug_type($key).').'
                );
            }
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * Resolve max tokens (class property > YAML > config)
     */
    protected function resolveMaxTokens(): int
    {
        if ($this->maxTokens !== null) {
            return $this->maxTokens;
        }

        $yamlMaxTokens = $this->metadata['max_tokens'] ?? null;
        if (is_int($yamlMaxTokens)) {
            return $yamlMaxTokens;
        }

        $configMaxTokens = config('prism-prompt.default_max_tokens', 4096);
        Assert::integer($configMaxTokens);

        return $configMaxTokens;
    }

    /**
     * Resolve temperature (class property > YAML > config)
     */
    protected function resolveTemperature(): float
    {
        if ($this->temperature !== null) {
            return $this->temperature;
        }

        $yamlTemperature = $this->metadata['temperature'] ?? null;
        if (is_numeric($yamlTemperature)) {
            return (float) $yamlTemperature;
        }

        $configTemperature = config('prism-prompt.default_temperature', 0.7);
        Assert::numeric($configTemperature);

        return (float) $configTemperature;
    }

    /**
     * Resolve provider tools (class property > YAML > empty)
     *
     * @return array<int, ProviderTool>
     */
    protected function resolveProviderTools(): array
    {
        if ($this->providerTools !== []) {
            return $this->providerTools;
        }

        $yamlTools = $this->metadata['provider_tools'] ?? null;
        if (! is_array($yamlTools)) {
            return [];
        }

        $tools = [];
        foreach ($yamlTools as $tool) {
            if (! is_array($tool) || ! isset($tool['type'])) {
                continue;
            }
            Assert::string($tool['type']);
            $name = isset($tool['name']) && is_string($tool['name']) ? $tool['name'] : null;
            /** @var array<string, mixed> $options */
            $options = isset($tool['options']) && is_array($tool['options']) ? $tool['options'] : [];
            $tools[] = new ProviderTool($tool['type'], $name, $options);
        }

        return $tools;
    }

    /**
     * Resolve custom function tools (class property only — closures cannot
     * live in YAML, so there is no YAML fallback unlike provider tools).
     *
     * @return array<int, Tool>
     */
    protected function resolveTools(): array
    {
        return $this->tools;
    }

    /**
     * Resolve max steps (class property > YAML > null)
     */
    protected function resolveMaxSteps(): ?int
    {
        if ($this->maxSteps !== null) {
            return $this->maxSteps;
        }

        $yamlMaxSteps = $this->metadata['max_steps'] ?? null;
        if (is_int($yamlMaxSteps)) {
            return $yamlMaxSteps;
        }

        return null;
    }

    /**
     * Resolve client options (class property > YAML > empty)
     *
     * @return array<string, mixed>
     */
    protected function resolveClientOptions(): array
    {
        if ($this->clientOptions !== []) {
            return $this->clientOptions;
        }

        $yamlOptions = $this->metadata['client_options'] ?? null;
        if (is_array($yamlOptions)) {
            /** @var array<string, mixed> $yamlOptions */
            return $yamlOptions;
        }

        return [];
    }
}
