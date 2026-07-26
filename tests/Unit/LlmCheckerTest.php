<?php

declare(strict_types=1);

use justinholtweb\redpen\checkers\LlmChecker;
use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\tests\Support\FakeHttpClient;

/**
 * The parsing and quote-location logic, exercised without Craft.
 *
 * `LlmChecker::check()` reads plugin settings, so these tests target the pure parts directly through
 * a small reflection helper. Availability gating and the full request path are covered by the
 * integration run against the harness, where settings actually exist.
 */
function llmParse(array $response): array
{
    $checker = new LlmChecker();
    $method = new ReflectionMethod($checker, 'parseFindings');
    $method->setAccessible(true);

    return $method->invoke($checker, $response);
}

function llmLocate(string $text, string $quote): ?int
{
    $checker = new LlmChecker();
    $method = new ReflectionMethod($checker, 'locate');
    $method->setAccessible(true);

    return $method->invoke($checker, $text, $quote);
}

function anthropicReply(array $findings): array
{
    return ['content' => [['type' => 'text', 'text' => json_encode(['findings' => $findings])]]];
}

function openAiReply(string $content): array
{
    return ['choices' => [['message' => ['content' => $content]]]];
}

describe('response parsing', function() {
    it('reads the Anthropic envelope', function() {
        $findings = llmParse(anthropicReply([
            ['quote' => 'She dont know', 'kind' => 'grammar', 'message' => 'Disagreement.', 'suggestion' => 'She doesn’t know'],
        ]));

        expect($findings)->toHaveCount(1);
        expect($findings[0]['quote'])->toBe('She dont know');
    });

    it('reads the OpenAI envelope', function() {
        $findings = llmParse(openAiReply('{"findings":[{"quote":"a","message":"b"}]}'));

        expect($findings)->toHaveCount(1);
    });

    it('digs JSON out of surrounding prose', function() {
        $findings = llmParse(openAiReply('Sure! Here you go: {"findings":[{"quote":"a","message":"b"}]} Hope that helps.'));

        expect($findings)->toHaveCount(1);
    });

    it('digs JSON out of code fences', function() {
        $findings = llmParse(openAiReply("```json\n{\"findings\":[{\"quote\":\"a\",\"message\":\"b\"}]}\n```"));

        expect($findings)->toHaveCount(1);
    });

    it('returns nothing for an empty findings list', function() {
        expect(llmParse(anthropicReply([])))->toBe([]);
    });

    it('returns nothing for unparseable content', function() {
        expect(llmParse(openAiReply('I am not JSON at all.')))->toBe([]);
    });

    it('returns nothing when findings is not a list', function() {
        expect(llmParse(openAiReply('{"findings":"nope"}')))->toBe([]);
    });

    it('returns nothing for an unrecognised envelope', function() {
        expect(llmParse(['unexpected' => true]))->toBe([]);
    });

    it('returns nothing for an empty response', function() {
        expect(llmParse([]))->toBe([]);
    });

    it('skips non-text Anthropic blocks', function() {
        $response = ['content' => [
            ['type' => 'thinking', 'thinking' => 'hmm'],
            ['type' => 'text', 'text' => '{"findings":[{"quote":"a","message":"b"}]}'],
        ]];

        expect(llmParse($response))->toHaveCount(1);
    });
});

describe('quote location', function() {
    it('finds an exact quote', function() {
        expect(llmLocate('The report was late.', 'was late'))->toBe(11);
    });

    it('tolerates differing whitespace', function() {
        expect(llmLocate("The report\nwas late.", 'report was'))->toBe(4);
    });

    it('returns null for a quote that is not there', function() {
        expect(llmLocate('The report was late.', 'entirely invented text'))->toBeNull();
    });

    it('returns null rather than zero for a hallucination', function() {
        // Anchoring a missing quote to offset 0 would highlight innocent copy, so it must be dropped.
        expect(llmLocate('Some real content here.', 'not present'))->not->toBe(0);
        expect(llmLocate('Some real content here.', 'not present'))->toBeNull();
    });

    it('finds a quote at the very start', function() {
        expect(llmLocate('Alpha beta gamma', 'Alpha'))->toBe(0);
    });
});

describe('FakeHttpClient', function() {
    it('records requests and returns queued responses in order', function() {
        $fake = (new FakeHttpClient())
            ->queueJson(['first' => true])
            ->queueJson(['second' => true]);

        expect($fake->post('https://a.test', ['x' => 1]))->toBe(['first' => true]);
        expect($fake->post('https://b.test', 'raw'))->toBe(['second' => true]);
        expect($fake->requestCount())->toBe(2);
        expect($fake->request(0)['url'])->toBe('https://a.test');
        expect($fake->formBody(0))->toBe(['x' => 1]);
    });

    it('decodes a JSON body', function() {
        $fake = (new FakeHttpClient())->queueJson([]);
        $fake->post('https://a.test', json_encode(['model' => 'x']));

        expect($fake->jsonBody(0))->toBe(['model' => 'x']);
    });

    it('throws a queued failure', function() {
        $fake = (new FakeHttpClient())->queueFailure('HTTP 401', 401);

        expect(fn() => $fake->post('https://a.test', []))
            ->toThrow(justinholtweb\redpen\http\HttpException::class);
    });

    it('makes an unexpected extra request loud', function() {
        $fake = new FakeHttpClient();

        expect(fn() => $fake->post('https://a.test', []))->toThrow(RuntimeException::class);
    });

    it('serves a fallback once the queue is empty', function() {
        $fake = (new FakeHttpClient())->alwaysJson(['ok' => true]);

        expect($fake->post('https://a.test', []))->toBe(['ok' => true]);
        expect($fake->post('https://a.test', []))->toBe(['ok' => true]);
    });
});

describe('severity policy', function() {
    it('keeps model findings advisory', function() {
        // A model's opinion must never block a save, so every LLM issue is a notice. Guarding the
        // constant here means a future change to the mapping has to be deliberate.
        expect(Issue::severityRank(Issue::SEVERITY_NOTICE))
            ->toBeLessThan(Issue::severityRank(Issue::SEVERITY_ERROR));
    });
});
