<?php

namespace justinholtweb\redpen\checkers;

use Craft;
use JsonException;
use justinholtweb\redpen\http\CurlHttpClient;
use justinholtweb\redpen\http\HttpClientInterface;
use justinholtweb\redpen\Log;
use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\models\Profile;
use justinholtweb\redpen\models\Settings;
use justinholtweb\redpen\Plugin;
use justinholtweb\redpen\text\Fragment;

/**
 * Grammar and brand-voice review from an LLM, on the site's own API key.
 *
 * This is the half of the job rules cannot do: real grammar, awkward phrasing, and whether a sentence
 * sounds like the organisation. The site owner pays for their own tokens, so there is no per-call cost
 * to RedPen and no shared quota to exhaust.
 *
 * Two things it deliberately does not do:
 *
 * - **It never rewrites anything.** Suggestions come back as replacements attached to a span, and the
 *   panel shows them for the editor to accept or reject. An editorial tool that silently changes copy
 *   is a liability, however good the model.
 * - **It never invents offsets.** Models are unreliable at character positions, so the model is asked
 *   for the exact quoted text and RedPen locates it itself. A quote it cannot find is discarded rather
 *   than anchored to a guess.
 */
class LlmChecker implements CheckerInterface
{
    private const DEFAULT_MODELS = [
        Settings::LLM_PROVIDER_ANTHROPIC => 'claude-sonnet-5',
        Settings::LLM_PROVIDER_OPENAI => 'gpt-4o-mini',
    ];

    private const ANTHROPIC_VERSION = '2023-06-01';

    /**
     * Skip anything shorter than this — a model call for six words is not worth the latency or cost.
     */
    private const MINIMUM_CHARACTERS = 80;

    public function __construct(
        private ?HttpClientInterface $httpClient = null,
    ) {
    }

    public function handle(): string
    {
        return Settings::BACKEND_LLM;
    }

    public function label(): string
    {
        return 'AI grammar review';
    }

    public function isAvailable(): bool
    {
        return $this->unavailableReason() === null;
    }

    public function unavailableReason(): ?string
    {
        if (!Plugin::getInstance()->isPro()) {
            return Craft::t('redpen', 'Requires RedPen Pro.');
        }

        /** @var Settings $settings */
        $settings = Plugin::getInstance()->getSettings();

        if ($settings->getLlmApiKey() === null) {
            return Craft::t('redpen', 'No API key set.');
        }

        return null;
    }

    public function check(array $fragments, Profile $profile): array
    {
        if (!$this->isAvailable()) {
            return [];
        }

        /** @var Settings $settings */
        $settings = Plugin::getInstance()->getSettings();
        $issues = [];

        foreach ($fragments as $fragment) {
            // Titles and labels are handled well by the rule engine and badly by a model asked to
            // review "prose" — and each one would be its own billed request.
            if (!$fragment->prose || strlen($fragment->text()) < self::MINIMUM_CHARACTERS) {
                continue;
            }

            foreach ($this->checkFragment($fragment, $settings, $profile) as $issue) {
                $issues[] = $issue->withFragment($fragment);
            }
        }

        return $issues;
    }

    /**
     * @return Issue[]
     */
    private function checkFragment(Fragment $fragment, Settings $settings, Profile $profile): array
    {
        $text = $fragment->text();
        $findings = $this->ask($text, $settings, $profile);
        $issues = [];

        foreach ($findings as $finding) {
            if (!is_array($finding)) {
                continue;
            }

            $quote = trim((string)($finding['quote'] ?? ''));
            $message = trim((string)($finding['message'] ?? ''));

            if ($quote === '' || $message === '') {
                continue;
            }

            // Locate the model's quote ourselves rather than trusting an offset it made up.
            $offset = $this->locate($text, $quote);

            if ($offset === null) {
                continue;
            }

            $suggestion = trim((string)($finding['suggestion'] ?? ''));

            $issues[] = new Issue(
                ruleId: 'llm.' . $this->slug((string)($finding['kind'] ?? 'grammar')),
                category: $this->category((string)($finding['kind'] ?? '')),
                // Advisory by default: a model's opinion should not block anyone's save.
                severity: Issue::SEVERITY_NOTICE,
                message: $message,
                offset: $offset,
                length: strlen($quote),
                suggestions: $suggestion !== '' ? [$suggestion] : [],
                replacement: $suggestion !== '' && $suggestion !== $quote ? $suggestion : null,
            );
        }

        return $issues;
    }

    /**
     * Sends one review request and returns the findings array.
     *
     * @return array<int, mixed>
     */
    private function ask(string $text, Settings $settings, Profile $profile): array
    {
        $provider = $settings->llmProvider;
        $model = Craft::parseEnv($settings->llmModel) ?: (self::DEFAULT_MODELS[$provider] ?? self::DEFAULT_MODELS[Settings::LLM_PROVIDER_ANTHROPIC]);
        $key = (string)$settings->getLlmApiKey();

        $response = $provider === Settings::LLM_PROVIDER_OPENAI
            ? $this->askOpenAi($text, $model, $key, $profile)
            : $this->askAnthropic($text, $model, $key, $profile);

        return $this->parseFindings($response);
    }

    /**
     * @return array<string, mixed>
     */
    private function askAnthropic(string $text, string $model, string $key, Profile $profile): array
    {
        return $this->client()->post(
            'https://api.anthropic.com/v1/messages',
            $this->encode([
                'model' => $model,
                'max_tokens' => 2000,
                'system' => $this->systemPrompt($profile),
                'messages' => [
                    ['role' => 'user', 'content' => $this->userPrompt($text)],
                ],
            ]),
            [
                'Content-Type' => 'application/json',
                'x-api-key' => $key,
                'anthropic-version' => self::ANTHROPIC_VERSION,
            ],
            30,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function askOpenAi(string $text, string $model, string $key, Profile $profile): array
    {
        return $this->client()->post(
            'https://api.openai.com/v1/chat/completions',
            $this->encode([
                'model' => $model,
                'max_completion_tokens' => 2000,
                'messages' => [
                    ['role' => 'system', 'content' => $this->systemPrompt($profile)],
                    ['role' => 'user', 'content' => $this->userPrompt($text)],
                ],
            ]),
            [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $key,
            ],
            30,
        );
    }

    private function systemPrompt(Profile $profile): string
    {
        $prompt = <<<'PROMPT'
        You are a copy editor reviewing website content. Report only concrete, defensible problems:
        grammar errors, subject-verb disagreement, wrong or missing words, broken or awkward phrasing,
        and mixed tense. Do not comment on style preferences, sentence length, word choice you merely
        dislike, or formatting. Do not suggest rewriting text that is already correct.

        Reply with JSON only, in this exact shape:

        {"findings":[{"quote":"the exact text with the problem","kind":"grammar|phrasing|spelling","message":"what is wrong, in one sentence","suggestion":"the corrected text, or an empty string"}]}

        The "quote" must be copied character for character from the input, and short — just the phrase at
        fault, never a whole paragraph. If there is nothing genuinely wrong, reply {"findings":[]}.
        PROMPT;

        $dictionary = $profile->dictionaryWords();

        if ($dictionary !== []) {
            // Without this the model reports the site's own product names as misspellings, every time.
            $prompt .= "\n\nTreat these as correctly spelled proper nouns: " . implode(', ', $dictionary) . '.';
        }

        return $prompt;
    }

    private function userPrompt(string $text): string
    {
        return "Review this content:\n\n" . $text;
    }

    /**
     * Pulls the findings list out of either provider's envelope.
     *
     * @param array<string, mixed> $response
     * @return array<int, mixed>
     */
    private function parseFindings(array $response): array
    {
        $content = $this->extractText($response);

        if ($content === null) {
            return [];
        }

        // Models wrap JSON in prose or fences however much you ask them not to, so take the outermost
        // object rather than assuming the whole reply is JSON.
        if (preg_match('/\{.*\}/s', $content, $match)) {
            $content = $match[0];
        }

        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            Log::warning('AI review returned unparseable JSON.');

            return [];
        }

        $findings = is_array($decoded) ? ($decoded['findings'] ?? null) : null;

        return is_array($findings) ? array_values($findings) : [];
    }

    /**
     * @param array<string, mixed> $response
     */
    private function extractText(array $response): ?string
    {
        // Anthropic: content is a list of blocks.
        if (isset($response['content']) && is_array($response['content'])) {
            foreach ($response['content'] as $block) {
                if (is_array($block) && ($block['type'] ?? null) === 'text' && isset($block['text'])) {
                    return (string)$block['text'];
                }
            }
        }

        // OpenAI: a single message on the first choice.
        $message = $response['choices'][0]['message']['content'] ?? null;

        return is_string($message) ? $message : null;
    }

    /**
     * Finds the model's quote in the text, tolerating whitespace differences.
     *
     * Returns null when it genuinely is not there — a hallucinated quote must be dropped, not anchored
     * to offset 0 where it would highlight innocent text.
     */
    private function locate(string $text, string $quote): ?int
    {
        $offset = strpos($text, $quote);

        if ($offset !== false) {
            return $offset;
        }

        // Retry allowing any whitespace run where the quote has one.
        $pattern = '/' . preg_replace('/\s+/', '\s+', preg_quote($quote, '/')) . '/u';

        if (preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE)) {
            return $match[0][1];
        }

        return null;
    }

    private function category(string $kind): string
    {
        return match (strtolower(trim($kind))) {
            'spelling' => Issue::CATEGORY_SPELLING,
            'phrasing', 'style' => Issue::CATEGORY_STYLE,
            default => Issue::CATEGORY_GRAMMAR,
        };
    }

    private function slug(string $kind): string
    {
        $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', trim($kind)) ?? '');

        return trim($slug, '-') ?: 'grammar';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function encode(array $payload): string
    {
        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private function client(): HttpClientInterface
    {
        return $this->httpClient ??= new CurlHttpClient();
    }

    /**
     * Swaps the transport. Used by tests to inject a fake.
     */
    public function setHttpClient(HttpClientInterface $client): void
    {
        $this->httpClient = $client;
    }
}
