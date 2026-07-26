<?php

namespace justinholtweb\redpen\checkers;

use Craft;
use justinholtweb\redpen\http\CurlHttpClient;
use justinholtweb\redpen\http\HttpClientInterface;
use justinholtweb\redpen\http\HttpException;
use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\models\Profile;
use justinholtweb\redpen\models\Settings;
use justinholtweb\redpen\Plugin;
use justinholtweb\redpen\text\Fragment;

/**
 * Grammar and spelling from a LanguageTool server the site hosts itself.
 *
 * **Never the public API.** `api.languagetool.org` explicitly prohibits automated requests, caps at 20
 * per IP per minute, and truncates suggestions at 30 misspelled words — and LanguageTool began putting
 * free cloud usage behind a paywall in December 2025. Defaulting to it would break every install at
 * once the first time they enforced any of that, so the endpoint ships empty and this backend simply
 * reports itself unavailable until an admin names their own server.
 *
 * Run one with: `docker run -d -p 8010:8010 erikvl87/languagetool`
 */
class LanguageToolChecker implements CheckerInterface
{
    /**
     * LanguageTool rule categories mapped onto RedPen's own.
     */
    private const CATEGORY_MAP = [
        'TYPOS' => Issue::CATEGORY_SPELLING,
        'GRAMMAR' => Issue::CATEGORY_GRAMMAR,
        'PUNCTUATION' => Issue::CATEGORY_TYPOGRAPHY,
        'TYPOGRAPHY' => Issue::CATEGORY_TYPOGRAPHY,
        'CASING' => Issue::CATEGORY_GRAMMAR,
        'COLLOCATIONS' => Issue::CATEGORY_GRAMMAR,
        'CONFUSED_WORDS' => Issue::CATEGORY_GRAMMAR,
        'REDUNDANCY' => Issue::CATEGORY_STYLE,
        'STYLE' => Issue::CATEGORY_STYLE,
        'GENDER_NEUTRALITY' => Issue::CATEGORY_INCLUSIVITY,
        'SEMANTICS' => Issue::CATEGORY_GRAMMAR,
        'MISC' => Issue::CATEGORY_GRAMMAR,
    ];

    public function __construct(
        private ?HttpClientInterface $httpClient = null,
    ) {
    }

    public function handle(): string
    {
        return Settings::BACKEND_LANGUAGETOOL;
    }

    public function label(): string
    {
        return 'LanguageTool (self-hosted)';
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

        if ($settings->getLanguageToolEndpoint() === null) {
            return Craft::t('redpen', 'No server URL set. RedPen only talks to a LanguageTool server you host yourself.');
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
        $endpoint = $settings->getLanguageToolEndpoint();
        $dictionary = array_map('mb_strtolower', $profile->dictionaryWords());
        $issues = [];

        foreach ($fragments as $fragment) {
            if ($fragment->isEmpty()) {
                continue;
            }

            foreach ($this->checkFragment($fragment, $endpoint, $settings, $dictionary) as $issue) {
                $issues[] = $issue->withFragment($fragment);
            }
        }

        return $issues;
    }

    /**
     * @param string[] $dictionary
     * @return Issue[]
     */
    private function checkFragment(Fragment $fragment, string $endpoint, Settings $settings, array $dictionary): array
    {
        // Send the plain-text rendering, not the markup: LanguageTool's own HTML handling is limited,
        // and offsets it returns against plain text map cleanly back through the fragment's offset map.
        $text = $fragment->text();

        $response = $this->client()->post(
            $endpoint . '/v2/check',
            [
                'text' => $text,
                'language' => $this->language($fragment, $settings),
                'level' => $settings->languageToolPicky ? 'picky' : 'default',
            ],
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            $settings->languageToolTimeout,
        );

        $matches = $response['matches'] ?? null;

        if (!is_array($matches)) {
            return [];
        }

        $issues = [];

        foreach ($matches as $match) {
            if (!is_array($match)) {
                continue;
            }

            $issue = $this->toIssue($match, $text, $dictionary);

            if ($issue !== null) {
                $issues[] = $issue;
            }
        }

        return $issues;
    }

    /**
     * Converts one LanguageTool match into an issue.
     *
     * @param array<string, mixed> $match
     * @param string[] $dictionary
     */
    private function toIssue(array $match, string $text, array $dictionary): ?Issue
    {
        $offset = (int)($match['offset'] ?? 0);
        $length = (int)($match['length'] ?? 0);

        if ($length <= 0) {
            return null;
        }

        $flagged = substr($text, $offset, $length);

        // The site's own dictionary wins over the server's opinion — that is what it is for.
        if (in_array(mb_strtolower(trim($flagged)), $dictionary, true)) {
            return null;
        }

        $rule = is_array($match['rule'] ?? null) ? $match['rule'] : [];
        $categoryId = (string)(($rule['category']['id'] ?? '') ?: 'MISC');
        $ruleId = (string)($rule['id'] ?? 'UNKNOWN');

        $suggestions = [];

        foreach ((array)($match['replacements'] ?? []) as $replacement) {
            $value = is_array($replacement) ? ($replacement['value'] ?? null) : $replacement;

            if (is_string($value) && $value !== '') {
                $suggestions[] = $value;
            }

            // LanguageTool can return dozens; more than a handful is unusable in a sidebar.
            if (count($suggestions) >= 5) {
                break;
            }
        }

        $category = self::CATEGORY_MAP[$categoryId] ?? Issue::CATEGORY_GRAMMAR;

        return new Issue(
            // Namespaced so a LanguageTool finding is distinguishable from a built-in rule, and so
            // dismissals of one never silence the other.
            ruleId: 'languagetool.' . strtolower($ruleId),
            category: $category,
            severity: $this->severityFor($category),
            message: $this->message($match),
            offset: $offset,
            length: $length,
            suggestions: $suggestions,
            replacement: count($suggestions) === 1 ? $suggestions[0] : null,
        );
    }

    /**
     * @param array<string, mixed> $match
     */
    private function message(array $match): string
    {
        $message = trim((string)($match['message'] ?? ''));

        if ($message !== '') {
            return $message;
        }

        $rule = is_array($match['rule'] ?? null) ? $match['rule'] : [];

        return trim((string)($rule['description'] ?? '')) ?: Craft::t('redpen', 'LanguageTool flagged this.');
    }

    /**
     * A misspelling is a mistake; a style opinion is not.
     */
    private function severityFor(string $category): string
    {
        return match ($category) {
            Issue::CATEGORY_SPELLING, Issue::CATEGORY_GRAMMAR => Issue::SEVERITY_WARNING,
            default => Issue::SEVERITY_NOTICE,
        };
    }

    private function language(Fragment $fragment, Settings $settings): string
    {
        // The element's own site language is more accurate than a global setting on a multi-site
        // install, so prefer it and fall back to the setting.
        return $fragment->language !== '' ? $fragment->language : $settings->language;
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

    /**
     * Confirms a server is reachable and speaks LanguageTool, for the settings screen.
     *
     * `$endpointOverride` lets an admin test a URL before saving it, which is when they most want to.
     *
     * @return array{ok: bool, message: string}
     */
    public function testConnection(?string $endpointOverride = null): array
    {
        /** @var Settings $settings */
        $settings = Plugin::getInstance()->getSettings();

        $endpoint = $endpointOverride !== null && trim($endpointOverride) !== ''
            ? rtrim(trim((string)Craft::parseEnv($endpointOverride)), '/')
            : $settings->getLanguageToolEndpoint();

        if ($endpoint === null || $endpoint === '') {
            return ['ok' => false, 'message' => Craft::t('redpen', 'No server URL set.')];
        }

        if (!filter_var($endpoint, FILTER_VALIDATE_URL)) {
            return ['ok' => false, 'message' => Craft::t('redpen', 'That isn’t a valid URL.')];
        }

        try {
            $response = $this->client()->post(
                $endpoint . '/v2/check',
                ['text' => 'This is a a test.', 'language' => 'en-US'],
                ['Content-Type' => 'application/x-www-form-urlencoded'],
                $settings->languageToolTimeout,
            );
        } catch (HttpException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }

        if (!isset($response['matches'])) {
            return ['ok' => false, 'message' => Craft::t('redpen', 'That URL answered, but not like a LanguageTool server.')];
        }

        $software = $response['software']['name'] ?? 'LanguageTool';
        $version = $response['software']['version'] ?? '?';

        return [
            'ok' => true,
            'message' => Craft::t('redpen', 'Connected to {software} {version}.', [
                'software' => $software,
                'version' => $version,
            ]),
        ];
    }
}
