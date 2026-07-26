<?php

declare(strict_types=1);

use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\models\ReviewResult;

function issue(string $severity = Issue::SEVERITY_WARNING, int $offset = 0, int $length = 0, string $rule = 'test.rule'): Issue
{
    return new Issue(
        ruleId: $rule,
        category: Issue::CATEGORY_STYLE,
        severity: $severity,
        message: 'Something is off.',
        offset: $offset,
        length: $length,
    );
}

describe('Issue', function() {
    it('maps a plain-space offset into the source', function() {
        $fragment = html('<p>We should utilize this.</p>');
        $offset = strpos($fragment->text(), 'utilize');
        $bound = issue(offset: $offset, length: 7)->withFragment($fragment);

        [$start, $length] = $bound->sourceRange();

        expect(substr($fragment->source, $start, $length))->toBe('utilize');
        expect($bound->flaggedText())->toBe('utilize');
    });

    it('does not remap a source-space offset', function() {
        $fragment = html('<p>a  b</p>');
        $sourceOffset = strpos($fragment->source, '  ');

        $bound = (new Issue(
            ruleId: 'typography.spacing',
            category: Issue::CATEGORY_TYPOGRAPHY,
            severity: Issue::SEVERITY_NOTICE,
            message: 'Double space.',
            offset: $sourceOffset,
            length: 2,
            sourceSpace: true,
        ))->withFragment($fragment);

        expect($bound->sourceRange())->toBe([$sourceOffset, 2]);
        expect($bound->flaggedText())->toBe('  ');
    });

    it('builds an excerpt from source space without leaving markup in it', function() {
        $fragment = html('<p>Some words before the  double space and some after.</p>');
        $offset = strpos($fragment->source, '  ');

        $bound = (new Issue(
            ruleId: 'typography.spacing',
            category: Issue::CATEGORY_TYPOGRAPHY,
            severity: Issue::SEVERITY_NOTICE,
            message: 'Double space.',
            offset: $offset,
            length: 2,
            sourceSpace: true,
        ))->withFragment($fragment);

        expect($bound->excerpt)->not->toContain('<');
        expect($bound->excerpt)->toContain('double space');
    });

    it('keeps the severity override', function() {
        expect(issue()->withSeverity(Issue::SEVERITY_ERROR)->severity)->toBe(Issue::SEVERITY_ERROR);
    });

    it('keeps sourceSpace through a severity change', function() {
        $original = new Issue(
            ruleId: 'a.b',
            category: Issue::CATEGORY_TYPOGRAPHY,
            severity: Issue::SEVERITY_NOTICE,
            message: 'x',
            sourceSpace: true,
        );

        expect($original->withSeverity(Issue::SEVERITY_ERROR)->sourceSpace)->toBeTrue();
    });

    it('hashes rule plus flagged text, so the same text under a different rule differs', function() {
        $fragment = plain('We utilize this.');
        $offset = strpos($fragment->text(), 'utilize');

        $a = issue(offset: $offset, length: 7, rule: 'rule.a')->withFragment($fragment);
        $b = issue(offset: $offset, length: 7, rule: 'rule.b')->withFragment($fragment);
        $c = issue(offset: $offset, length: 7, rule: 'rule.a')->withFragment($fragment);

        expect($a->textHash())->not->toBe($b->textHash());
        expect($a->textHash())->toBe($c->textHash());
        expect(strlen($a->textHash()))->toBe(40);
    });

    it('ranks severities', function() {
        expect(Issue::severityRank(Issue::SEVERITY_ERROR))
            ->toBeGreaterThan(Issue::severityRank(Issue::SEVERITY_WARNING));
        expect(Issue::severityRank(Issue::SEVERITY_WARNING))
            ->toBeGreaterThan(Issue::severityRank(Issue::SEVERITY_NOTICE));
    });

    it('treats an unknown severity as the lowest rank', function() {
        expect(Issue::severityRank('nonsense'))->toBe(0);
    });

    it('compares against a threshold', function() {
        expect(issue(Issue::SEVERITY_ERROR)->isAtLeast(Issue::SEVERITY_WARNING))->toBeTrue();
        expect(issue(Issue::SEVERITY_NOTICE)->isAtLeast(Issue::SEVERITY_WARNING))->toBeFalse();
    });

    it('serialises everything the panel needs', function() {
        $fragment = html('<p>We should utilize this.</p>');
        $offset = strpos($fragment->text(), 'utilize');
        $array = issue(offset: $offset, length: 7)->withFragment($fragment)->toArray();

        expect($array)->toHaveKeys([
            'ruleId', 'category', 'severity', 'message', 'offset', 'length',
            'sourceOffset', 'sourceLength', 'excerpt', 'flagged', 'suggestions',
            'replacement', 'fieldHandle', 'path', 'label', 'textHash',
        ]);
        expect($array['flagged'])->toBe('utilize');
        expect(substr($fragment->source, $array['sourceOffset'], $array['sourceLength']))->toBe('utilize');
    });

    it('survives having no fragment', function() {
        $bare = issue(offset: 5, length: 3);

        expect($bare->flaggedText())->toBe('');
        expect($bare->sourceRange())->toBe([5, 3]);
        expect($bare->path())->toBe('');
    });
});

describe('ReviewResult', function() {
    it('scores a clean result 100', function() {
        expect((new ReviewResult())->score())->toBe(100.0);
        expect((new ReviewResult())->isClean())->toBeTrue();
    });

    it('counts by severity', function() {
        $result = new ReviewResult(issues: [
            issue(Issue::SEVERITY_ERROR),
            issue(Issue::SEVERITY_WARNING),
            issue(Issue::SEVERITY_WARNING),
        ]);

        expect($result->count())->toBe(3);
        expect($result->countAt(Issue::SEVERITY_WARNING))->toBe(2);
        expect($result->countAt(Issue::SEVERITY_NOTICE))->toBe(0);
    });

    it('detects blocking issues', function() {
        expect((new ReviewResult(issues: [issue(Issue::SEVERITY_ERROR)]))->hasBlockingIssues())->toBeTrue();
        expect((new ReviewResult(issues: [issue(Issue::SEVERITY_WARNING)]))->hasBlockingIssues())->toBeFalse();
    });

    it('scales the score against word count', function() {
        $issues = [issue(Issue::SEVERITY_WARNING), issue(Issue::SEVERITY_WARNING)];

        $long = (new ReviewResult(issues: $issues, wordCount: 2000))->score();
        $short = (new ReviewResult(issues: $issues, wordCount: 40))->score();

        // The same two findings should read as clean copy in a feature and as a problem in a promo.
        expect($long)->toBeGreaterThan($short);
        expect($long)->toBeGreaterThan(95.0);
    });

    it('weights an error more heavily than a notice', function() {
        $error = (new ReviewResult(issues: [issue(Issue::SEVERITY_ERROR)], wordCount: 500))->score();
        $notice = (new ReviewResult(issues: [issue(Issue::SEVERITY_NOTICE)], wordCount: 500))->score();

        expect($notice)->toBeGreaterThan($error);
    });

    it('never scores below zero', function() {
        $issues = array_fill(0, 200, issue(Issue::SEVERITY_ERROR));

        expect((new ReviewResult(issues: $issues, wordCount: 10))->score())->toBe(0.0);
    });

    it('groups by path and category', function() {
        $a = issue()->withFragment(plain('one'));
        $result = new ReviewResult(issues: [$a, $a]);

        expect($result->byPath())->toHaveKey('body');
        expect($result->byPath()['body'])->toHaveCount(2);
        expect($result->byCategory())->toHaveKey(Issue::CATEGORY_STYLE);
    });

    it('serialises counts, score and failures', function() {
        $array = (new ReviewResult(
            issues: [issue(Issue::SEVERITY_ERROR)],
            fragmentCount: 3,
            durationMs: 12,
            backendFailures: ['languagetool' => 'timed out'],
            wordCount: 100,
        ))->toArray();

        expect($array['counts']['total'])->toBe(1);
        expect($array['counts'][Issue::SEVERITY_ERROR])->toBe(1);
        expect($array['fragmentCount'])->toBe(3);
        expect($array['durationMs'])->toBe(12);
        expect($array['wordCount'])->toBe(100);
        expect($array['backendFailures'])->toBe(['languagetool' => 'timed out']);
    });
});
