# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.25.0] - 2026-12-18

### Added — `gemini` の思考の量 (`thinkingLevel`)

- 提供者 `gemini` の依頼でも、クラスの性質 `protected ?string $effort` と宣言ファイルの `effort` が効く。送る形は `['thinkingLevel' => 値]` (HTTP の本文では `generationConfig.thinkingConfig.thinkingLevel`)。値は渡された文字列をそのまま送り、受ける値はモデルの事実としてアプリが持つ。
- 設定 `default_effort` は `anthropic` だけに効き、`gemini` の依頼には何も足さない。
- `anthropic`・`openai` の依頼の形は 0.24.0 と変わらない。

### Changed

- 宣言ファイルの `reasoning_effort` を `gemini` の依頼で書いたときの `InvalidArgumentException` の文言が、「思考の量を受けない提供元」から `which is not the reasoning effort key of provider "gemini" (use "effort").` に変わった。
- `gemini` の依頼の宣言ファイルに `effort` を書いていたものは、例外でなく `thinkingLevel` として送られるようになる (今まで誤りだったものが動く向き)。思考の量を受けない提供元 (例 `mistral`) の拒み方は変わらない。

## [0.24.0] - 2026-12-13

### Added — 誤りの記録の差し込み口 (`ErrorRecorder`)

失敗した operation が例外について書き残すものを、アプリが差し替えられるようにした。

- 新しい契約 `Kent013\PrismPrompt\Operation\Contracts\ErrorRecorder` (`message(Throwable): string` と `trace(Throwable): ?string`)。
- 既定の `Kent013\PrismPrompt\Operation\VerbatimErrorRecorder` は今までと同じ値 (`getMessage()` と `getTraceAsString()`) を返す。サービスプロバイダが `bindIf` で結ぶので、アプリが先に結んだ実装は上書きしない。
- `PromptOperationHandle::fail()` と、phase の失敗の記録 (`recordPhaseError`)、事象 `PromptJobFailed`・`PromptJobPhaseFailed` の `errorMessage` が、この記録を通る。
  `last_error_message` (`prism_prompt_jobs`) と `error_message`・`error_trace` (`prism_prompt_job_attempts`) に書かれる値が対象。`trace()` が null なら `error_trace` は null。
- 結ばない限り振る舞いは 0.23.0 と変わらない。

## [0.23.0] - 2026-12-13

main の 0.22.x の線と、適応的な思考の `effort` を足した `feat/effort-adaptive-thinking` の線 (公開していない 0.21.0 相当) をまとめた版。

### Added

- 設定 `prism-prompt.default_effort` (既定 `null`)。値を持つときに限り、`anthropic` の依頼に `thinking: {type: adaptive}` と `effort` を送る。
  `null` と空文字は未設定と同じ。文字列でなければ `InvalidArgumentException`。`openai` など `anthropic` 以外の依頼には何も足さない。
- クラスの性質 `protected ?string $effort`。依頼ごとの思考の量で、効く提供者 (`openai`・`anthropic`) 以外では `InvalidArgumentException`。
- `Kent013\PrismPrompt\Exceptions\PromptRefusedException` (`PromptFinishReasonException` の子)。構築子は `(string $promptClass, string $provider = 'anthropic')`。

思考の量は `resolveProviderOptions()` の 1 か所で決まる。値の決め方は次の順 (先に当たったものを使う): クラスの性質 `$effort` → YAML の提供者の鍵 (`effort` / `reasoning_effort`) → 設定 `default_effort` (`anthropic` だけ)。
送る形は `openai` が `['reasoning' => ['effort' => 値]]`、`anthropic` が `['effort' => 値]`。設定 `default_effort` が値を持つときは、値の出所によらず `anthropic` に `['thinking' => ['type' => 'adaptive']]` を足す。
設定の `provider_options.{提供者}` とは合成し、宣言の側が勝つ。`PromptPool` (一括の束) は YAML の `effort` だけを送り、`default_effort` と `thinking` は送らない
(Anthropic は適応的な思考と強制の `tool_choice` を同時に受けない)。`default_effort` を設定しない利用者の依頼の形は 0.22.x と変わらない。

### Changed

- 既定のモデルを `claude-sonnet-4-5-20250929` から `claude-sonnet-5-5` にした (`default_model`・`PromptTemplate`・`ResolvesProviderConfig`・README・docs・examples・テストの fixture)。
  提供元が旧いモデルを 2026-11-30 に引退させるため。料金表には `claude-sonnet-5-5` の行を足し、旧い `claude-sonnet-4-5-20250929` の行は残す (旧いモデルを名指す利用者の費用の計算を保つ)。
- `PromptFinishReasonException` の `final` を外した。`PromptRefusedException` が子になる。
- Anthropic の終了理由が `Refusal` のとき、`PromptFinishReasonException` の子の `PromptRefusedException` を投げる (捕まえ方は変わらない)。
  投げる時機は 0.22.1 のまま、`PromptExecutionCompleted` を出した後で、`PromptExecutionFailed` は出さない (使用量と費用は完了の出来事に残る)。
  OpenAI など `anthropic` 以外の応答は今までどおり見ない。

### Fixed

- Prism v0.102 以上で、Anthropic の思考のトークンを出力の費用に二重に数えていた。v0.102 以降は `Usage::$completionTokens` が思考の分を含み `thoughtTokens` はその内数なので、`LlmPricingService::calculate()` へ渡さない
  (`calculate()` の引数と、思考を別に数える古い Prism での振る舞いは変えない)。OpenAI は 0.21.0 の修正のとおり常に渡さない。
- `PromptFake::assertPromptContains()` が `Message` の契約に無い `$content` を、文字列の性質として持つメッセージだけから読む。

## [0.22.1] - 2026-12-08

### Fixed — Anthropic の通常でない終了理由を本文の空の応答として返していた

Prism 0.101 から、Anthropic の拒否 (`refusal`)・未知の終了理由・送り直し (`max_steps`) を使い切った `pause_turn` が例外にならず、本文の空の応答として返る。
`executePrism()` と `executePrismStructured()` は、提供者が `anthropic` で最後の段の終了理由が `Stop`・`Length`・`ToolCalls` のどれでもないとき、
`PromptExecutionCompleted` を出した後に `PromptFinishReasonException` (`PrismException` の子。`promptClass`・`provider`・`finishReason` を持つ。メッセージに応答の本文を入れない) を投げる。
`PromptExecutionFailed` は出さない (使用量と費用は完了の出来事に残る)。OpenAI の応答と `Prompt::fake` の経路は見ない。`PromptPool` は Prism を通らないので変えない。

## [0.22.0] - 2026-12-08

### Added — YAML の推論の深さ (`reasoning_effort` / `effort`)

prompt YAML の鍵 `reasoning_effort` (OpenAI) と `effort` (Anthropic) を読み、Prism の provider options へ変換して送る。
OpenAI は `['reasoning' => ['effort' => 値]]`、Anthropic は `['effort' => 値]` (本文の `output_config.effort`)。
設定の既定 (`prism-prompt.provider_options`) と 1 回で合成して `withProviderOptions()` に渡す (同じ鍵は prompt の宣言が勝つ)。
一括の束 (`MessagesRequestBuilder`) も `output_config.effort` を載せる。新しい公開の関数 `Prompt::getReasoningEffort(string $provider): ?string`。
解決した提供者と合わない鍵・`openai` と `anthropic` 以外の提供者での鍵・空の値は、送る前に `InvalidArgumentException`。
値の範囲 (どのモデルがどの値を受け付けるか) はライブラリでは見ない。鍵の無い prompt の依頼は今と変わらない。

### Changed — Prism の下限

Anthropic の `effort` を送れる Prism 0.101 以上を要する (`^0.101|^0.102|^0.103|^1.0`)。

## [0.21.0] - 2026-12-08

### Added — 提供者ごとの既定の provider options

設定 `prism-prompt.provider_options` (提供者の名前 → provider options の連想配列。既定は空) を足した。
`executePrism()` と `executePrismStructured()` が、解決した提供者の名前の行が空でない配列のときだけ `withProviderOptions()` に渡す。
行が無い提供者の依頼は今と変わらない。例: `['openai' => ['store' => false]]` で OpenAI へ送る依頼に常に `store: false` を載せる。
埋め込み (`EmbeddingPrompt`) と一括の束 (`MessagesRequestBuilder`。Anthropic だけ) は対象にしない。

### Fixed — OpenAI の推論のトークンを費用に二重に数えていた

OpenAI の応答の `output_tokens` は推論のトークンを含む。費用の計算が `thoughtTokens` を出力の単価でもう一度数えていたので、提供者が `openai` のときは `thoughtTokens` を計算へ渡さない
(出力の費用 = `output_tokens` × 出力の単価)。使用量の記録の `thoughtTokens` はそのまま残す。ほかの提供者は変えない。

## [0.20.3] - 2026-12-06

### Fixed — 点を含むモデル名の単価が引けず 0 ドルになっていた

`LlmPricingService::resolvePricing()` が単価を `config("prism-prompt-pricing.models.{$provider}.{$model}")` で引いていたため、
モデル名の点 (`gpt-5.4`、`gemini-3.5-flash-lite` など) が設定の入れ子の区切りに読まれ、表に載せても引けずに
`unknown_model_behavior` の扱い (既定は 0 ドル) になっていた。提供者とモデルの名前の 2 段の添字で引くように直した。
設定の鍵の形 (`models.{provider}.{model}` の入れ子の配列。モデルの鍵は提供元の名前そのもの) は変えない。

- 末尾が `-YYYY-MM-DD` の日付の版の名前 (OpenAI が応答で名乗る形。`gpt-5.4-2026-03-05`) は、表にその名前が無いときだけ、日付を外した名前で引く。
  完全一致が先に勝つ。Anthropic の `-YYYYMMDD` (区切りなし) の形は外さない。
- 表に無い組の扱い (`zero` / `throw`・警告のログ・`source` が `unknown_model:{provider}/{model}` で、渡された名前のまま) は変えない。
- 0.20.2 の修正 (JSON の解析の失敗のログ) は版の印 (タグ) を持たずに main に入っていた。この版で初めてタグに載る。

## [0.20.2] - 2026-10-20

### Fixed — JSON の解析の失敗のログに LLM の応答の全文を書かない

`extractJson()` が `JsonException` を受けたときの `Log::error('[PrismPrompt] JSON parse error', ...)` が、
文脈に LLM の応答の全文 (`content`) を載せていた。応答は利用者の自由記述を含みうるので、運用の記録に残さない。
文脈は `content_length` (応答の長さ) と `error` (`JsonException` の文。誤りの種類と位置で本文を含まない) にした。
メッセージの文、投げる `InvalidJsonResponseException` の文と前の例外は変えない。

## [0.20.1] - 2026-07-07

### Fixed — style: v0.19.x 系統コードの pint 準拠

v0.19.0/v0.19.1 で入った shared-prefix caching のコード（`Prompt.php` sections 処理 /
`MessagesRequestBuilder` / `WithCacheBreakpointsTest`）に、利用側アプリ (aigenba) の
pint 全量パス（v0.18.0 後の style 統一）が当たっていなかったため、CI の `pint --test`
が fail していた。挙動変更なしの style-only 修正。

## [0.20.0] - 2026-07-06

### Added — カスタム関数ツール (`withTools`)

`Prism\Prism\Tool`（closure handler 付きのカスタム関数ツール）を単発実行経路
(`executeSync()` / `execute()`、text と structured の両方) に渡せる
`withTools(array $tools)` / `resolveTools()` を追加した。

- ツールは closure を持つため **YAML では宣言できない**（クラスプロパティのみ。
  `provider_tools` / `max_steps` と異なり YAML fallback は無い）。
- `resolveTools()` が空配列を返す場合は従来と同一リクエスト（後方互換）。
- ツールループ（tool call → closure 実行 → 継続）は Prism のプロバイダハンドラ内で
  完結し、`withMaxSteps()` / YAML `max_steps` が上限になる。累計 usage / stepCount は
  従来どおり `PromptExecutionCompleted` に載る。

#### 影響ファイル

- `src/Prompt.php`: `$tools` プロパティ + `withTools()` + `resolveTools()` +
  `executePrism()` / `executePrismStructured()` への `withTools` 配線

## [0.19.1] - 2026-07 (記録の補完)

- images-only の `__prefix_end` 境界の regression fix（release/v0.19.1 由来。リリース時に CHANGELOG 未記載だったため 0.20.0 で補完）

## [0.19.0] - 2026-07 (記録の補完)

- `post_sections` + 特殊 cache breakpoint keys (`__system` / `__prefix_end`) による shared-prefix caching（release/v0.19.0 由来。同上）

## [0.18.0] - 2026-07-01

### Added — 単発実行 (executeSync) でのプロンプトキャッシュ

`withCacheBreakpoints()` が **単発実行経路** (`executeSync()` / `execute()`、
text と `Prism::structured()` の両方) でも cache_control を送出するようになった。
従来 cache breakpoint は `PromptPool` 経由 (`MessagesRequestBuilder`) でしか反映されず、
`executeSync()` では**無視されていた** (breakpoint を付けても Prism 標準経路で素通り)。

`Prompt` に `resolveSystemAndMessages()` / `buildCachedSystemAndMessages()` を追加し、
cache breakpoint 設定時は「breakpoint までの安定 `sections` + `system_prompt`」を
cache_control(ephemeral) 付きの `SystemMessage` に、breakpoint 以降の可変 `sections` を
`UserMessage` にまとめて Prism へ渡す。安定プレフィックスが `system` ブロックに載るため、
prefix が大きくなりプロバイダの最小キャッシュ長 (例: Anthropic Haiku の 4096 トークン) も
クリアしやすい。

- 効果は `usage.cacheReadInputTokens` (記録される cost イベント) で観測できる。
- **cache breakpoint 未設定のプロンプトは挙動不変** (`executePrism` / `executePrismStructured` が
  `SystemMessage` を文字列でなくオブジェクトで `withSystemPrompt()` に渡す点のみ変更。キャッシュ
  無しでは同一リクエスト)。

#### 影響ファイル

- `src/Prompt.php` — `resolveSystemAndMessages()` / `buildCachedSystemAndMessages()` 追加、
  `executePrism()` / `executePrismStructured()` の system/message 振り分けを差し替え
- `tests/Unit/WithCacheBreakpointsTest.php` — 単発実行キャッシュの分離テスト追加
- `docs/parallel-execution.md`, `README.md` — 単発実行キャッシュの記述追加

## [0.17.0] - 2026-06-26

### Added — pool/warmup 経路の LLM usage 捕捉

`PromptPool` 経由 (warmup + parallel) の呼び出しは `executePrism()` を通らず
`PromptExecutionCompleted` を発火しないため、pooled batch の per-call token usage が
コスト台帳から不可視だった。pool 応答パース時に Anthropic の `usage` / `model` /
request-id + raw body を prompt に捕捉する hook を追加し、`executeWithWarmup()` 後に
`$prompt->getPoolCallMeta()` で out-of-band にコスト記録できるようにした。

- `Prompt::getPoolCallMeta(): ?PoolCallMeta` — サポート対象の公開アクセサ
- `Prompt::capturePoolCallMeta(...)` — `@internal` (PromptPool 専用)
- `Kent013\PrismPrompt\Values\PoolCallMeta` — 不変値オブジェクト (usage / model / requestId / rawBody)
- request-id は `request-id` レスポンスヘッダ優先、無ければ body の `id` に fallback

package は cost を計算せず raw `usage` map のみ保持する (pricing/USD 変換はアプリ層)。

#### 影響ファイル

- `src/Prompt.php`
- `src/PromptPool.php`
- `src/Values/PoolCallMeta.php` (新規)
- `docs/parallel-execution.md`

## [0.16.0] - 2026-05-29

### Added — pool path での forced tool-use (構造化出力)

`PromptPool` 経由の prompt が tool_use で構造化 JSON を返せるようにした。free-form
```` ```json ```` の構文破綻 (未エスケープ引用符等) を構造的に除去する用途。

- `Prompt::getPoolToolConfig(): ?array` — null (既定) で従来挙動 (tools 付与なし=byte 互換)
- `Prompt::parseToolInputForPool(array $input, string $rawResponseBody)` — tool input + 生 body から TResponse 構築
- `MessagesRequestBuilder`: `getPoolToolConfig` 非 null 時のみ tools/tool_choice を組立
- `PromptPool::parse`: content の tool_use block を優先、無ければ従来 text 抽出に fallback

## [0.15.1] - 2026-05-08

### Changed — phpdoc スタイル統一

`@param` ブロックと `@return` の間にあった空行を削除して phpdoc を
連続記述に統一した。pint の `phpdoc_separation` ルール挙動と
プロジェクトの phpdoc スタイル方針 (連続記述) を合わせるための
純粋なスタイル変更で、ランタイム挙動の変更はない。

#### 影響ファイル

- `src/Prompt.php`
- `src/PromptPool.php`
- `src/Operation/PromptOperationHandle.php`
- `src/Providers/Anthropic/MessagesRequestBuilder.php`
- `src/Traits/ResolvesProviderConfig.php`
- `src/Traits/ValidatesPromptVariables.php`
- `tests/Unit/StructuredPathTest.php`

## [0.15.0] - 2026-05-05

### Added — `Prism::structured()` 統合 (`getJsonSchema` / `parseStructured`)

LLM 応答契約を YAML 内の自然言語指示から PHP の `Prism\Prism\Contracts\Schema`
に集約する 2 個のフックを `Prompt` 基底に追加。Subclass が
`getJsonSchema()` を override して Schema を返すと、`execute()` /
`executeSync()` は `Prism::structured()->withSchema()->asStructured()` 経路に
切り替わり、decode された配列を `parseStructured()` に渡す。

#### 新規 API

| メンバ | 役割 |
|--------|------|
| `protected getJsonSchema(): ?Schema` | non-null を返すと structured 経路へ。`null` (default) は legacy text + `extractJson()` を維持 |
| `protected parseStructured(array $data): mixed` | structured 経路の subclass パース hook。default 実装は `parseResponse(json_encode($data))` で legacy 経路にフォールバック |
| `protected executePrismStructured(Schema $schema): array` | structured 経路の本体 (subclass からは override 不要) |

#### 変更点

- `PromptExecutionCompleted::$response` の型を
  `Prism\Prism\Text\Response|Prism\Prism\Structured\Response` に union 化。
  両者とも `->text` を持つため legacy listener は無改変で動作。
  structured 専用 field (`->structured`) を読みたい listener は `instanceof`
  で型を絞ること。
- `executePrismStructured()` は `executePrism()` と完全に同形の builder
  構築 (system prompt / messages / providerTools / maxSteps / clientOptions)
  と event 発火 (`PromptExecutionCompleted` / `PromptExecutionFailed` の payload
  schema は両経路で一致) を行う。
- `Prompt::fake([TextResponseFake])` を structured 経路に当てた場合の
  `normalizeFakeResponseToStructured()` private helper を追加。
  空文字 / list 配列 / 数値キー / scalar (string / int) はすべて
  `InvalidJsonResponseException` で fail-fast。

#### 依存関係

- `react/async ^4.3` を `require-dev` から **`require` に昇格**。
  公開 `execute()` API が `React\Async\async` を runtime で呼ぶため、
  これまでは利用者が明示インストールしないと `execute()` が runtime で
  fail し得た (実態と乖離していた `suggest: react/promise` は撤去)。
- `phpstan.neon` の `#React\\Async\\async#` / `#React\\Promise\\PromiseInterface#`
  ignore パターンを撤去 (依存解決後は実エラー化を許容)。

#### 動作互換

- `getJsonSchema()` の default は `null` のため、**既存 subclass は無改変で
  従来の text + `extractJson()` 経路で動作**する (BC break なし)。
- `PromptExecutionCompleted::$response` の union 化は `TextResponse` 単一型を
  受けていた listener に対しても互換 (両者 `->text` を共有)。

#### Migration (推奨経路)

新規 prompt は最初から structured 経路を選び、既存 prompt は段階的に
移行する。手順は [docs/structured-output.md](docs/structured-output.md) §Migration
を参照。

#### Documentation

- [docs/structured-output.md](docs/structured-output.md) (新規)
- [README.md](README.md) — 「Subclassing」「At a glance」を schema 経路前提で更新
- [examples/13-structured-output.php](examples/13-structured-output.php) (新規)

## [0.14.6] - 2026-04-28

### Style — PHP-CS-Fixer auto-fix carry-over

`examples/12-bundle-pipeline.php` と `tests/Operation/{OperationTestCase,PromptOperationTest}.php`
に残っていた PHP-CS-Fixer 系の style 違反を解消した。

#### 変更内容

- `tests/Operation/OperationTestCase.php`: `\Illuminate\Database\Eloquent\Concerns\HasUlids`
  を inline FQN ではなく top の `use` 宣言に統一
- `tests/Operation/PromptOperationTest.php`: `\TypeError` / `\RuntimeException` の
  inline backslash 表記をグローバル名前空間直書きに統一 (このファイルは namespace 無し)
- `examples/12-bundle-pipeline.php`: 補間を含まない double quote 文字列を
  single quote に統一

#### 動作

- 動作互換 (公開 API / event / DB schema 変更なし)
- v0.14.5 利用 app は無変更で動く

#### Migration

不要 (style cleanup のみ)。

## [0.14.5] - 2026-04-28

### Changed — examples を全て英語化

`examples/01-12` の日本語コメント・サンプル文字列を全て英語に置き換えた。
パッケージ自体は英語圏に publish される前提なので、サンプルだけ日本語が残って
いると新規ユーザーが読み解けない問題があった。

#### 変更内容

- 全 12 ファイル (`01-basic-system-prompt.php` 〜 `12-bundle-pipeline.php`)
  のコメント・サンプル会話・YAML サンプル内の文字列を英訳
- コード (識別子・API 呼び出し) は無変更
- v0.14.4 までの動作・公開 API には一切影響なし

#### Migration

不要 (ドキュメント/サンプル整理のみ)。

## [0.14.4] - 2026-04-28

### Refactored — `follow()` terminal 判定 sequence の共通化

`PromptOperationHandle::resolveFollowResult()` private helper を導入し、
while loop 終了直後と deadline 到達時で同じ terminal 状態解決ロジックを通すよう統一。

#### 修正の背景

v0.14.3 で deadline 到達時に最終 fresh load + terminal 判定を追加した際、
loop 内の terminal 判定 (status='completed'/'failed'/'cancelled') と deadline 後の
terminal 判定が同じ status マッピングを 2 か所で書く形になっていた。
将来 terminal 状態を追加する際に片方だけ更新する乖離リスクがあったため、
private helper に集約して一本化する内部リファクタ。

#### 動作

- 動作互換 (外部 API / event / DB schema 変更なし)
- v0.14.3 利用 app は無変更で動く (Codex R1 Suggestion ベース)

#### Migration

不要。

## [0.14.3] - 2026-04-28

### Fixed — `follow()` deadline 到達時の terminal 再判定

`PromptOperationHandle::follow()` は while loop が deadline を超えると無条件に
`FollowResult::timeout()` を返していたため、「最終 sleep 中に leader が完了したのに
follower が timeout を報告する」 race が起き得た。

#### 修正の背景

監査で「`follow()` は最後に terminal 再判定もしません」と指摘された。例:
- maxWait=120s, leader が 119.9s で complete
- follower の最終 poll は 117s で実行 → 次の sleep が 2s で deadline 到達 → timeout 返却
- しかし実際は leader 既完了 → 同 key 再 claim すると `AlreadyCompleted` が返る

#### 動作

deadline 到達後、loop を抜ける前に最終 fresh load を行い、
- `completed` → `FollowResult::completed`
- `failed` → `FollowResult::failed`
- `cancelled` → `FollowResult::cancelled`
- `stale` (heartbeat 切れ) → `FollowResult::stale`
- まだ generating なら `FollowResult::timeout` を返す

を再判定する。これにより poll 間隔 / deadline のズレで「実際は完了しているのに timeout」
となる false negative が解消される。

#### Migration

不要 (シグネチャ変更なし)。既存利用箇所は自動的に新挙動を享受する。

## [0.14.2] - 2026-04-28

### Added — lease semantic drift 検出 (`LeaseSemanticMismatchException`)

`PromptOperationBuilder::claimOrFollow()` で、既存 PromptJob と claim 時の
`serialization_group` / `heartbeat_ttl_seconds` が一致しない場合に
`LeaseSemanticMismatchException` を throw する。

#### 修正の背景

監査で「lease semantic drift を検出していない」と指摘された。例:
- 既存 owner が `heartbeat_ttl=180s` で動いているのに、新 claim が `heartbeat_ttl=90s` で
  follower 待機 → leader 健全でも 90s で stale 判定して takeover してしまう
- 既存 Job が `serialization_group="encounter-write:abc"` で row lock 取っているのに、
  新 claim が違う group を指定 → 並行 LLM 呼び出しが起きうる

これらは subtle で、phase manifest 整合性検査だけでは捕まえられない。

#### 動作

- INSERT 直後 (`serialization_group === null && heartbeat_ttl_seconds === 0`) は
  claim 値で upgrade される (既存挙動維持)
- 既存値と新 claim 値が異なる場合 `LeaseSemanticMismatchException` を throw

#### Migration

- 既存 deployment で claim パラメータを変更する場合は `operationVersion` を bump する
- 既存 Job の retention を待ってから新 semantics に切り替える

#### Migration code path 例

```php
// 旧: heartbeat_ttl=90 で運用中
PromptOperation::for($scope, 'op', $key)->withHeartbeatTtl(90)->claimOrFollow();

// 新: 180 に変えたい場合は operationVersion を bump
PromptOperation::for($scope, 'op', $key)
    ->withOperationVersion(2) // 旧 v1 Job と namespace が分かれる
    ->withHeartbeatTtl(180)
    ->claimOrFollow();
```

## [0.14.1] - 2026-04-28

### Fixed — `streamingPhase()` の generic 型を厳格化 (PHPStan 型伝播)

`streamingPhase()` の `@param` / `@return` を `@template TKey, TYield` ベースの generic 化。

#### 修正の背景

v0.14.0 のシグネチャは `Closure(...): \Generator<mixed, mixed, mixed, mixed>` /
`@return \Generator<mixed, mixed, mixed, mixed>` と loose だったため、app 側で
`\Generator<int, array{event: string, data: array<string, mixed>}>` のような厳格な戻り値型を
持つ method 内で `yield from $handle->streamingPhase(...)` を書くと PHPStan が
`generator.keyType` / `generator.valueType` エラーを出していた。

#### 動作

- `body` の yield 型 (`TKey`, `TYield`) を `@template` で取り出し、`@return` に伝播
- 既存の v0.14.0 利用箇所は変更不要 (シグネチャ互換)

#### Migration

```php
// Before (PHPStan で yield from の戻り値が mixed 扱い)
yield from $handle->streamingPhase('phase', function () {
    yield ['event' => 'x', 'data' => []];
});

// After (yield 型が body から推論され caller の Generator 型と整合)
// → app 側コード変更不要
```

## [0.14.0] - 2026-04-28

### Added — `streamingPhase()` API for SSE/streaming pipelines inside phase scope

`PromptOperationHandle::streamingPhase()` を追加。`phase()` と異なり body は Generator を
返し、その yield が caller に forward される。SSE / streaming pipeline を phase scope に
取り込むための新 API。

#### 修正の背景

v0.13.0 までは `phase()` body 内で `yield` できず、SSE pipeline (Generator) を phase scope
に取り込めなかった。app 側で「phase は no-op marker、pipeline は phase の外で yield」
パターンで回避していたが、これは:

- 実 work が lease (heartbeat-aware) の外で走る
- TTL 切れ / reset で別 owner が takeover した後、旧 owner が message を再永続化できる
- 監査 (該当 app の comprehensive-audit) で Critical 1 として指摘された構造的問題

#### 使用例

```php
yield from $handle->streamingPhase('send-message-pipeline', function ($phase) {
    // SSE event を caller に forward しつつ、phase scope 内で実 work が走る
    yield from $pipeline->stream();
});
$handle->complete();
```

#### 動作

1. body が Generator を返す
2. 各 yield 値を caller に forward
3. body 完了後に commit transaction (phase row insert / llm_call_log 紐付け / heartbeat)
4. body 内で例外 → recordPhaseError + PromptJobPhaseFailed event 発火
5. 既に completed な phase は body を呼ばず onSkipped 起動

#### 互換性

- `phase()` API は不変 (内部で commit transaction を共通 helper `commitPhase()` に切り出し)
- `phase()` 利用 app は無変更で動く
- `streamingPhase()` 利用は app 側の opt-in
- migration 不要 (DB schema 不変)

#### Tests

`tests/Operation/PromptOperationTest.php` に 4 件追加:
- yield forward + commit transaction
- body が Generator を返さないと TypeError
- body 内 throw で fail event 発火 + recordPhaseError
- completed phase スキップ + onSkipped

---

## [0.13.0] - 2026-04-27

### Changed — `scope_id` を string 化 (BREAKING for users of v0.12.0)

`PromptOperation` の scope モデルとして `HasUlids` 等の string 主キーを持つ
モデルもサポートするため、`scope_id` を `unsignedBigInteger` から `string(255)` に変更。

#### 修正の背景 (v0.12.0 のバグ)

v0.12.0 では `PromptOperationBuilder` が `(int) $this->scope->getKey()` でキャストして
`scope_id` を確定していた。これは `HasUlids` 等の string 主キー (例: ULID
"01kq6hd3yytp6r4jdz7hfst5y4") を持つモデルに対して致命的な collision を引き起こした:

- ULID は時刻接頭辞のため、同じ年内のすべての ULID が `01...` で始まる
- PHP の `(int) "01kq..."` は `1` を返す (先頭の数字部分のみ parse)
- 結果として **同じ年に作られた全 Encounter が `scope_id=1` に collision** していた
- 同じ idempotency_key を別 Encounter で使うと UNIQUE 制約違反、または誤った dedup

#### 変更点

- `prism_prompt_jobs.scope_id`: `unsignedBigInteger` → `string(255)`
- `prism_prompt_serialization_locks.scope_id`: 同上
- `PromptOperationBuilder`: `(int) $scope->getKey()` → `(string) $scope->getKey()`
- `PromptJob` model: cast `'scope_id' => 'integer'` → `'string'`
- `PromptSerializationLock` model: 同上
- `PromptOperationHandle` / `BlockedBySerialization` / `InternalPromptJobPhase` /
  `PromptMetadataBuilder`: コンストラクタ引数の `int $scopeId` → `string $scopeId`

#### 影響

- v0.12.0 で integer 主キー (autoincrement / `bigInteger`) のモデルを使っていたユーザー:
  PHP は integer も `(string)` cast で動くため、コードレベルでは互換。ただし migration
  を再適用する必要がある (既存データは migration で型変更が必要)
- v0.12.0 で string 主キー (HasUlids 等) のモデルを使っていたユーザー: 上記 collision バグから救済される
- migration: 既存テーブルの型変更が必要 (`Schema::table` で `string` への ALTER COLUMN)。
  すでに本番投入してデータがある環境では schema 変更時のデータ migration が必要

#### Test

`tests/Operation/PromptOperationTest.php` に `v0.13.0: ULID 主キーの scope モデルでも
(int) cast collision なく 1 model = 1 scope_id で識別される` を追加。

---

## [0.12.0] - 2026-04-26

### Added — Prompt Operation 基盤 (opt-in)

LLM 呼び出しを含む operation を妨害 (リロード / LLM 失敗 / プロセスクラッシュ /
2 タブ並行) に対して堅牢化し、途中から再開可能にする Job 基盤。
`Prompt` クラスは無変更。`PromptOperation` を独立 coordinator として追加。

- **`Kent013\PrismPrompt\Operation\PromptOperation::for($scope, $operationName, $idempotencyKey, $version=1)`** — entry point。
  - `->withPhases(['phase-a', 'phase-b'])` で phase manifest を宣言
  - `->withSerializationGroup('training-write:42')` で同一 scope 内の別 operation との排他制御
  - `->withHeartbeatTtl(90)` で stale 検知の閾値秒数を設定
  - `->withRetryFailed(true)` (default) で `failed` 状態の Job も再 claim 可能
  - `->claimOrFollow()` で `ClaimResult` を返す
- **`ClaimResult` sealed 6 種** — `OwnerClaim` / `SameOperationFollower` / `BlockedBySerialization` / `AlreadyCompleted` / `AlreadyFailed` / `AlreadyCancelled`
- **`PromptOperationHandle`** — Owner 専用 API:
  - `->phase($name, $body, ?$onSkipped, ?$onCommit)` — phase 実行ラッパー。body 内で
    LLM 呼び出し + 副作用永続化を行い、`onCommit` が phase row insert と同一
    transaction 内で実行される (副作用の draft → active promote 等)
  - `->complete(?$onCommit)` — 全 phase 完了検証後に status='completed'
  - `->fail($e, ?$onFail)` — エラー記録
  - `->cancel($reason, ?$onCancel)` — 明示キャンセル
  - `->follow(): FollowResult` — Follower 専用、leader の完了を polling
  - `->metadata()` — `Prompt::withMetadata()` 用の metadata builder
- **`PromptJobPhase` interface** — body 内で受け取る phase handle:
  - `attachLlmCallLog(int $logId)` / `attachLlmCallByCorrelationId(string $cid)` で
    phase ↔ llm_call_log を紐付け (correlation_id は 2 段階解決で event listener 経由
    の遅延記録にも対応)
  - `setOutputReference(string)` / `heartbeat()` (long-running phase 用)
- **DB schema** — `prism_prompt_jobs` / `_job_attempts` / `_job_phases` /
  `_job_phase_llm_calls` / `_serialization_locks` / `_pending_llm_call_resolutions` の
  6 テーブル。`config('prism-prompt.jobs.table_prefix')` でプレフィックス変更可
- **Lifecycle events** (全て `ShouldDispatchAfterCommit`):
  `PromptJobClaimed` / `PromptJobPhaseStarted` / `PromptJobPhaseCompleted` /
  `PromptJobPhaseFailed` / `PromptJobCompleted` / `PromptJobFailed` /
  `PromptJobCancelled` / `PromptJobStaleDetected`
- **`ResolvePendingLlmCallReferences` listener** — `PromptExecutionCompleted` 受信時に
  pending 行を解決 (after-commit listener 等で llm_call_logs が後から記録されるケースに対応)
- **`prism:prompt-jobs:prune` artisan command** — retention 設定に従って古い行を削除
  (`completed: 30d` / `failed: 90d` / `cancelled: 90d` がデフォルト、env で上書き可)
- **`config/prism-prompt.php` の `jobs` セクション** — `enabled=true` (default) で migration が
  load される。`PRISM_PROMPT_JOBS_ENABLED=false` で無効化可能

### Notes

- 既存ユーザーは何もしなくても動作変化なし (Job 機能は opt-in: `enabled=true` がデフォルト
  だが、`PromptOperation::for()` を呼ばない限り何も起きない)
- 既存 `Prompt::execute()` / `executeSync()` / `Prompt::fake()` は完全互換
- migration は `loadMigrationsFrom` で自動 load される。テスト環境で disable したい場合は
  `prism-prompt.jobs.enabled=false` にする

## [0.11.0] - 2026-04-24

### Added

- **`Prompt::withCacheBreakpoints(array $sectionToCacheType): static`** — mark YAML `sections:` entries whose rendered content should be emitted with a provider cache-control marker (e.g. Anthropic `cache_control: {type: ephemeral}`). Unknown section names fail fast with `InvalidCacheBreakpointException` so typos do not silently disable caching.
- **`CacheType` enum** (`Kent013\PrismPrompt\Values\CacheType`) — currently declares the `Ephemeral` case; the enum string value matches the Anthropic API value verbatim so callers can serialize directly.
- **`PromptPool::executeWithWarmup(array $prompts, ?int $concurrency = null, ?MessagesRequestBuilder $builder = null): array`** — execute a batch of prompts against the Anthropic Messages API with **warmup-then-parallel** semantics:
  1. The first prompt is sent alone so any `cache_control: ephemeral` breakpoints get written to the provider cache.
  2. The remaining prompts are fired in parallel chunks of up to `concurrency` requests at a time, so each of them reads the warm cache entry populated by step 1.
  - Bypasses Prism's builder (retry, trace, etc.) so HTTP failures surface to the caller's retry strategy (e.g. Laravel job `$tries`). Domain mapping (index → axis / category / etc.) happens upstream via `PoolExecutionException::getPromptIndex()`.
  - `concurrency` defaults to `config('prism-prompt.pool.concurrency')` (env `PRISM_PROMPT_POOL_CONCURRENCY`; accepts both int and numeric strings from `.env`; null = no cap beyond the remaining-prompt count).
  - Optional `$builder` parameter accepts a preconfigured `MessagesRequestBuilder` (e.g. with a tenant-specific API key) or a test double; defaults to `app(MessagesRequestBuilder::class)`.
- **`MessagesRequestBuilder`** (`Kent013\PrismPrompt\Providers\Anthropic\MessagesRequestBuilder`) — builds a byte-stable Anthropic Messages API payload (url / headers / body) from a `Prompt` instance. Used by `PromptPool` for both the warmup single-shot and each parallel call so the provider sees byte-identical request bodies (required for cache key hits to register). Constructor accepts optional `?string $apiKey` for explicit runtime override; falls back to `config('prism.providers.anthropic.api_key')` when null. `cache_control` is GA on the 2023-06-01 API family and does **not** require the former `anthropic-beta: prompt-caching-2024-07-31` header, so the builder keeps its header set minimal.
- **`PoolExecutionException`** — thrown on any single-prompt failure inside `PromptPool::executeWithWarmup`. Carries `getPromptIndex(): int` (position in the input list; warmup = 0) and the underlying `Throwable` as `$previous`, so callers can map back to their own domain identifier.
- **`InvalidCacheBreakpointException`** — thrown from `withCacheBreakpoints()` when a section name is not declared under YAML `sections:`.
- **Public hooks on `Prompt`** for direct-HTTP request builders that bypass `executePrism()`:
  - `getRenderedSections(): array<string,string>` — Blade-render each YAML `sections:` entry at call-time.
  - `getRenderedSystemPrompt(): string` — Blade-render `system_prompt:` (`''` when absent).
  - `getImagePaths(): list<string>` — base returns `[]`; subclasses override when they support image inputs.
  - `getCacheBreakpoints(): array<string,CacheType>`, `getClientOptions(): array<string,mixed>`, `getModel(): string`, `getMaxTokens(): int` — expose resolved runtime config for the HTTP layer.
  - `renderUserPromptForPool(): string`, `parseResponseForPool(string): mixed` — **`@internal` public hooks** used by `PromptPool` to bridge to the subclass's protected `render()` / `parseResponse()`. **Not covered by SemVer BC promises; end-user code should continue using `executeSync()` / `execute()`.**

### Config

- **`prism-prompt.pool.concurrency`** (`env('PRISM_PROMPT_POOL_CONCURRENCY')`) — default concurrency for `PromptPool::executeWithWarmup`. Accepts `null` / `""` / int / positive numeric-string; any other value (negative, float, non-numeric string, bool) raises `InvalidArgumentException` at execution time.

### Testing

- 22 regression tests added across two new suites:
  - `tests/Unit/WithCacheBreakpointsTest.php` (8): known/unknown section names, section rendering with template variables, no-sections default, system-prompt accessor, model / max_tokens / client_options / image accessors.
  - `tests/Unit/PromptPoolTest.php` (14): single-prompt shortcut, warmup-then-parallel order, `cache_control` attachment, header/body shape, HTTP 500 → `PoolExecutionException(index=0)`, concurrency-arg validation, config-capped concurrency, empty-input rejection, second-chunk index preservation (`getPromptIndex` = 2), API-key non-leak into exception messages, builder injection override, numeric-string config acceptance (`.env`), non-numeric-string rejection.
- Package total: 153 → 175 tests (+22); 382 → 430 assertions.

### Notes

- `PromptPool` is Anthropic-specific in this release. Non-Anthropic providers should continue calling `Prompt::executeSync()` / `execute()` via Prism.
- The `@internal` hooks (`renderUserPromptForPool` / `parseResponseForPool`) are public because PHP requires public visibility for cross-class access without reflection; they are not part of the end-user API surface.

## [0.10.0] - 2026-04-20

### Added

- **`Prompt::installFake(PromptFake $fake)` static method** — public injection point for custom `PromptFake` instances (typically subclasses with specialized `nextResponse()` behaviour). Useful for browser/E2E tests that need a deterministic fake keyed by prompt class, where the default sequence-based `PromptFake` returned by `Prompt::fake($responses)` is insufficient.
  - Backwards compatible: does not modify `fake()` / `getFake()` / `isFaking()` / `stopFaking()` semantics.
  - Shares the same static `$fake` slot as `fake()` — calling one overrides the other.

### Testing

- 3 regression tests added in `tests/Unit/PromptTest.php`:
  - `installFake` replaces the active fake instance with a custom one
  - `installFake` and `fake()` share the same static slot
  - `installFake` accepts `PromptFake` subclasses

## [0.9.0] - 2026-04-18

### Added

- **`UserInput` value object for prompt-injection mitigation** (`Kent013\PrismPrompt\Values\UserInput`):
  - Wrap untrusted end-user-supplied strings before injecting them into a prompt template.
  - `UserInput::from($value)` factory or `UserInput::withTag($value, 'user_query')` for a custom tag name.
  - On render, content is wrapped in `<user_input> ... </user_input>` delimiters so the model can be instructed to treat it as data, not instructions.
  - **Breakout escape** is **case-insensitive and whitespace-tolerant** via regex `/<\s*\/?\s*TAG\s*>/i`: closing/opening variants such as `</user_input>`, `</USER_INPUT>`, `</User_Input>`, `</user_input >`, `<\n/user_input\n>`, `</  user_input  >` are all rewritten to `<user_input_escaped>` / `</user_input_escaped>`, so an adversarial user cannot close the boundary and inject at the surrounding prompt level.
  - Implements `Illuminate\Contracts\Support\Htmlable` so the default Blade `{{ $var }}` syntax emits the tagged content verbatim without `htmlspecialchars` mangling. No YAML/template changes are required to adopt it — only the caller side switches from `$raw` to `UserInput::from($raw)`.
- **`DefensiveInstructions` helper** (`Kent013\PrismPrompt\Values\DefensiveInstructions`):
  - `forUserInput(string $tag = 'user_input')` returns an English paragraph (as `Illuminate\Support\HtmlString`) explaining the `<user_input>` security boundary to the model (forbids treating tagged content as instructions, persona overrides, system-prompt disclosure, tool calls, etc.).
  - `forUserInputJa()` returns the same guidance in Japanese for localised system prompts.
  - Returns `HtmlString` so Blade's default `{{ $var }}` syntax keeps the `<user_input>` tag visible in the rendered system prompt (no `htmlspecialchars` mangling).
  - Intended to be prepended in `system_prompt` YAML or in a subclass's `buildSystemMessage()`.
  - **Not a security guarantee** — combine with output constraints, authorisation checks, and output validation in the application layer.

### Changed

- Documentation-only: README gains a **"Prompt Injection Mitigation"** section describing `UserInput` + `DefensiveInstructions`, plus a new example file [`examples/06-user-input-defense.php`](examples/06-user-input-defense.php) showing the typical call pattern and breakout-escape behaviour.

### Testing

- **43 dedicated injection-attack tests** (package total: 94 → 150 tests, +56, 376 assertions):
  - Close-tag breakouts in 10 variants (lowercase / uppercase / mixed-case / random-case / leading-whitespace / trailing-whitespace / inner-whitespace / multi-space / newline-separated / stacked).
  - Open-tag attack variants and nested `<user_input>` attempts.
  - Already-escaped `</user_input_escaped>` in legitimate content is left untouched (no re-escape loop).
  - Multi-slot isolation: `user_query` and `user_document` regions do not cross-contaminate.
  - 7 real-world jailbreak payloads via Pest `dataset()`: delimiter-closure / markdown-wrapped breaks / stacked-break-reopen / long-prefix decoys / unicode-combined / mixed-case close / whitespace-padded close.
  - Edge cases: 1MB content, whitespace-only content, binary bytes (`\x00..\xff`).
  - Documented limitations (non-goals): fullwidth homoglyph `＜/user_input＞`, HTML-entity form `&lt;/user_input&gt;`, and social-engineering style injections are intentionally NOT neutralised — the guarantee is purely structural (delimiter integrity).
  - Blade integration: `{{ $var }}` + `{!! $var !!}` + concatenation + idempotency across multiple `toHtml()` calls.
  - Structural immutability via `ReflectionClass::isReadOnly()`.
  - End-to-end `Prompt::fake()` flow verifying the LLM receives exactly one real delimiter pair per `UserInput` slot regardless of attack shape, and that `DefensiveInstructions` actually lands in the system message via YAML `{{ ::forUserInput() }}`.

### Notes

- Backward compatible. Existing YAML templates and Prompt subclasses continue to work unchanged; `UserInput` is entirely opt-in on the caller side.

## [0.8.1] - 2026-04-14

### Changed

- Documentation-only release. No code changes.
- **README rewrite** for v0.7 / v0.8 surface:
  - Features list: added event-driven hooks, `withMetadata()`, built-in USD cost calculation, and listener-based debug logging.
  - New **"Events & Metadata"** section documenting `PromptExecutionCompleted` / `PromptExecutionFailed` payloads and `withMetadata()` merge behavior.
  - New **"USD Cost Calculation"** section covering the pricing table, snapshot audit trail, `cost === null` vs `unknown_model:...` zero-cost snapshot distinction, and the deliberate out-of-scope status of FX conversion and persistence.
  - Rewrote **"Debug Logging"** to describe the listener-based architecture (`PerformanceLogListener`, `PerformanceDebugFileListener`) instead of the in-line logger removed in v0.7.
  - Removed the stale **"Custom Logger"** subsection whose `getPerformanceLogger()` override hook no longer exists on `Prompt`. Added a note that `EmbeddingPrompt` still uses the `PerformanceLoggerInterface` contract.
  - **Configuration Reference** split into `config/prism-prompt.php` and `config/prism-prompt-pricing.php` tables, plus a second `vendor:publish` command for the pricing tag.
- **New example**: [`examples/05-events-and-cost.php`](examples/05-events-and-cost.php) — subscribing to events, attaching caller-side metadata, reading `CostCalculation`, and handling the `cost === null` failure path vs the `unknown_model:...` zero-cost snapshot.

## [0.8.0] - 2026-04-14

### Added

- **Built-in USD cost calculation**: `PromptExecutionCompleted` now carries a `cost: ?CostCalculation` field populated automatically from the configured pricing table. Consumers no longer need to re-implement per-model pricing.
- **`Kent013\PrismPrompt\Pricing\LlmPricingService`**: Resolves per-model prices from `config/prism-prompt-pricing.php` and produces a `CostCalculation` (input / output / cache-write / cache-read / total USD) along with an immutable `PricingSnapshot` for audit.
  - Bills reasoning/thought tokens at the output rate.
  - Unknown models fall back to a zero-cost snapshot (with throttled warning) by default; switch to `unknown_model_behavior = throw` to fail loudly.
- **`Kent013\PrismPrompt\Pricing\CostCalculation`** and **`PricingSnapshot`** DTOs. `PricingSnapshot` round-trips via `toArray()` / `fromArray()` for persistence.
- **Shipped default pricing** (`config/prism-prompt-pricing.php`) for current Anthropic Claude models. Publish with `php artisan vendor:publish --tag=prism-prompt-pricing` and override in your app to keep up with vendor price changes.

### Changed

- `Prompt::executePrism()` now computes cost via the `LlmPricingService` singleton (bound in `PromptServiceProvider`) before dispatching `PromptExecutionCompleted`. If the service is unavailable or pricing resolution throws unexpectedly, `cost` is left `null` and the error is logged — the LLM call itself is never affected.
- `PromptExecutionCompleted::$cost` is a non-breaking additive field (defaults to `null`). Existing listeners continue to work unchanged.

### Notes

- FX conversion (e.g. USD→JPY) and cost persistence are intentionally **not** in the package. Apps that need non-USD accounting or historical cost logs should subscribe to `PromptExecutionCompleted` and handle those concerns locally.

## [0.7.0] - 2026-04-14

### Added

- **Event-driven execution hooks**: `Prompt::executeSync()` now dispatches Laravel events so that callers (apps, other packages) can hook into successful completions and failures without subclassing.
  - `PromptExecutionCompleted` — carries `executionId`, `promptClass`, `promptTemplate`, `provider`, `model`, `finishReason`, `stepCount`, `totalUsage`, `durationMs`, `requestId`, `response`, and caller-supplied `metadata`.
  - `PromptExecutionFailed` — carries the failing `exception` plus timing/provider info. Failed calls may still have incurred API cost, so observers can still record them.
- **`Prompt::withMetadata(array $metadata)`**: Attach arbitrary caller context (e.g. `evaluation_id`, `persona_id`) that flows through into both events. Multiple calls merge.
- **Listener-based debug logging**: `PerformanceLogListener` and `PerformanceDebugFileListener` replace the in-line `PerformanceLogger` calls previously embedded in `Prompt::executeSync()`. They are auto-wired when `prism-prompt.debug.enabled` / `prism-prompt.debug.save_files` are on — behavior is unchanged for existing users.

### Changed

- `Prompt::executeSync()` no longer calls `PerformanceLogger` directly; logging happens via `PromptExecutionCompleted` → `PerformanceLogListener`. Debug-file output moves to `PerformanceDebugFileListener`. No user-visible config changes.
- Event dispatch and listener errors are caught and logged (not re-thrown), so logging failures cannot break user-facing LLM calls.

### Notes

- `PerformanceLogger` and `PerformanceLoggerInterface` are retained for `EmbeddingPrompt`, which has **not** been migrated to events in this release. Its behavior is unchanged.

## [0.6.0] - 2026-02-14

### Added

- **Message-based API (`withMessages`)**: Replaced internal `withPrompt()` with `withMessages()` for proper system/user/assistant role separation
  - `buildMessages()`: Full control over the message array (override for custom structures)
  - `buildSystemMessage()`: Override to customize the system message
  - `buildConversationMessages()`: Override to customize user/assistant messages
  - `renderSystemPrompt()`: Renders the `system_prompt` field from YAML with Blade
  - `validateMessages()`: Validates message constraints (non-empty, last must be UserMessage, single SystemMessage at position 0)
- **YAML `system_prompt` field**: New field in YAML templates for system-role content, rendered via Blade with template variables
- **`PromptTemplate::$systemPrompt`**: New property loaded from YAML `system_prompt` field
- **New PromptFake assertion methods**:
  - `assertSystemMessageContains(string $text)`: Assert system message contains text
  - `assertUserMessageContains(string $text)`: Assert user message contains text
  - `assertMessageCount(int $expectedCount)`: Assert number of messages
  - `assertHasSystemMessage()`: Assert a system message exists

### Changed

- **Breaking**: `Prompt::executePrism()` now uses `withMessages()` instead of `withPrompt()`
- **Breaking**: `PromptFake::record()` now accepts `array $messages` instead of `string $prompt`
- `assertPromptContains()` now searches across all message contents (backward compatible in usage)

## [0.5.0] - 2026-02-14

### Added

- **Multiple Provider Fallback**: Automatic provider/model selection based on available API keys
  - `withApiKeys(array $apiKeys)`: Set multiple API keys for automatic selection
  - `withProviderConfigs(array $configs)`: Set multiple provider configurations with additional options
  - `models` field in YAML: Specify available models with priority order
  - Automatic selection from `models` list when multiple API keys are provided
  - Falls back to default `provider`/`model` when no match found
- **Priority-based Selection**: Lower priority number = higher priority (e.g., `priority: 1` before `priority: 2`)

### Changed

- `Prompt::executePrism()` now uses `selectOptimalProvider()` for provider selection
- `EmbeddingPrompt::executePrismEmbedding()` now uses `selectOptimalProvider()` for provider selection

### Internal

- Added `ResolvesProviderConfig::selectOptimalProvider()` method
- Added `ResolvesProviderConfig::selectFromModels()` method
- Added `$availableProviders` property to track multiple provider configurations

## [0.4.1] - 2026-02-06

### Changed

- `PromptTemplate` から `final` を削除（サブクラスで拡張可能に）
- `$promptsDirectory` プロパティを追加（YAMLサブディレクトリの指定をサポート）

### Removed

- `LoadsPromptTemplate` trait（不要なため削除）
- `PromptTemplateNotFoundException`, `InvalidTemplatePathException`（LoadsPromptTemplate削除に伴い）

## [0.4.0] - 2026-02-06

### Added

- **`Prompt::load()`**: YAML名を指定するだけでPromptを実行可能（PHPクラス不要）
  - `Prompt::load('greeting', ['userName' => 'Alice'])->executeSync()`
  - Returns raw text via `TextPrompt` (concrete `Prompt<string>`)
- **`EmbeddingPrompt::load()`**: YAML名を指定するだけでEmbeddingを実行可能
  - `EmbeddingPrompt::load('document-embedding')->executeSync('text')`
- **`TextPrompt`**: `Prompt<string>` の具象クラス（`load()` ファクトリで使用）
- **`$promptName` プロパティ**: サブクラスでYAML相対パスを指定（例: `'standard/greeting'`）
- **命名規則によるYAML解決**: クラス名から自動導出（`HintGenerationPrompt` → `hint_generation.yaml`）

### Changed

- `getTemplatePath()` を abstract から通常メソッドに変更（`ResolvesProviderConfig` trait）
- `EmbeddingPrompt` を abstract から具象クラスに変更

## [0.3.0] - 2026-02-06

### Added

- **EmbeddingPrompt**: Base class for embedding generation via `Prism::embeddings()`
  - `executeSync(string $text)` and `execute(string $text)` methods
  - Resolution priority: class property > YAML template > config default
  - Performance logging support
- **EmbeddingPrompt Testing**: `EmbeddingPrompt::fake()` API for mocking embedding executions
  - `EmbeddingResponseFake` builder with `withEmbedding()` and `withUsage()`
  - `EmbeddingPromptFake` with assertions (`assertCallCount`, `assertTextContains`, `assertProvider`, `assertModel`)
- **ResolvesProviderConfig trait**: Extracted shared provider/model resolution logic for reuse between Prompt and EmbeddingPrompt
- Config keys: `default_embedding_provider`, `default_embedding_model`

### Changed

- Refactored `Prompt` to use `ResolvesProviderConfig` trait (no breaking changes)

## [0.2.0] - 2026-02-06

### Added

- **Runtime API Key Configuration**: `withApiKey()` and `withProviderConfig()` methods for runtime provider configuration
- **Testing Support**: `Prompt::fake()` API similar to `Prism::fake()` for mocking prompt executions in tests
  - `TextResponseFake` builder for creating fake responses
  - `PromptFake` with assertion methods (`assertCallCount`, `assertPromptContains`, `assertProvider`, `assertModel`, etc.)
- **Performance Logging**: `PerformanceLogger` class for debugging LLM calls
  - Configurable via `prism-prompt.debug.*` config keys
  - Optional file saving for prompts, responses, and metadata
- **PerformanceLoggerInterface**: Contract for custom logger implementations

### Changed

- Namespace changed from `Because\PrismPrompt` to `Kent013\PrismPrompt`

## [0.1.0] - 2026-02-05

### Added

- Initial release
- `Prompt` base class with Mailable-like API
- `PromptTemplate` for YAML-based template loading
- `LoadsPromptTemplate` trait for template resolution
- `ValidatesPromptVariables` trait for variable validation
- Configuration for default provider, model, max tokens, and temperature
- YAML template caching support
