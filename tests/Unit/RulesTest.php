<?php

declare(strict_types=1);

use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\rules\accessibility\ImageAltRule;
use justinholtweb\redpen\rules\accessibility\LinkTextRule;
use justinholtweb\redpen\rules\grammar\RepeatedWordsRule;
use justinholtweb\redpen\rules\inclusivity\InclusiveTermsRule;
use justinholtweb\redpen\rules\readability\GradeLevelRule;
use justinholtweb\redpen\rules\structure\HeadingHierarchyRule;
use justinholtweb\redpen\rules\style\PassiveVoiceRule;
use justinholtweb\redpen\rules\style\SentenceLengthRule;
use justinholtweb\redpen\rules\style\WeaselWordsRule;
use justinholtweb\redpen\rules\terminology\BannedTermsRule;
use justinholtweb\redpen\rules\terminology\BrandCapitalizationRule;
use justinholtweb\redpen\rules\typography\SpacingRule;

describe('BannedTermsRule', function() {
    $terms = ['terms' => "utilize => use\nleverage => use|apply\nsynergy"];

    it('finds a banned term and offers the replacement', function() use ($terms) {
        $issues = runRule(new BannedTermsRule(), plain('We should utilize this.'), $terms);

        expect($issues)->toHaveCount(1);
        expect($issues[0]->flaggedText())->toBe('utilize');
        expect($issues[0]->replacement)->toBe('use');
    });

    it('offers no single replacement when there are several alternatives', function() use ($terms) {
        $issues = runRule(new BannedTermsRule(), plain('We should leverage this.'), $terms);

        expect($issues[0]->suggestions)->toBe(['use', 'apply']);
        expect($issues[0]->replacement)->toBeNull();
    });

    it('flags a bare term with no suggestion', function() use ($terms) {
        $issues = runRule(new BannedTermsRule(), plain('All about synergy here.'), $terms);

        expect($issues)->toHaveCount(1);
        expect($issues[0]->suggestions)->toBe([]);
    });

    it('respects word boundaries', function() use ($terms) {
        expect(runRule(new BannedTermsRule(), plain('The utilization was fine.'), $terms))->toBe([]);
    });

    it('is case-insensitive by default', function() use ($terms) {
        expect(runRule(new BannedTermsRule(), plain('Utilize it.'), $terms))->toHaveCount(1);
    });

    it('honours case sensitivity when asked', function() use ($terms) {
        $options = $terms + ['caseSensitive' => true];

        expect(runRule(new BannedTermsRule(), plain('Utilize it.'), $options))->toBe([]);
        expect(runRule(new BannedTermsRule(), plain('utilize it.'), $options))->toHaveCount(1);
    });

    it('matches a multi-word phrase across a line break', function() {
        $issues = runRule(new BannedTermsRule(), plain("Please click\nhere now."), ['terms' => 'click here']);

        expect($issues)->toHaveCount(1);
    });

    it('ignores comment lines and blanks in the term list', function() {
        $issues = runRule(new BannedTermsRule(), plain('A normal sentence.'), ['terms' => "# a comment\n\n   \n"]);

        expect($issues)->toBe([]);
    });

    it('accepts = and : as separators', function() {
        foreach (['utilize = use', 'utilize : use'] as $line) {
            $issues = runRule(new BannedTermsRule(), plain('We utilize it.'), ['terms' => $line]);

            expect($issues[0]->replacement)->toBe('use');
        }
    });

    it('finds nothing with an empty list', function() {
        expect(runRule(new BannedTermsRule(), plain('Anything at all.'), ['terms' => '']))->toBe([]);
    });

    it('applies to non-prose fields such as titles', function() use ($terms) {
        expect((new BannedTermsRule())->prosePartOnly())->toBeFalse();
        expect(runRule(new BannedTermsRule(), plain('We utilize things', false), $terms))->toHaveCount(1);
    });

    it('does not leak one call’s case setting into the next', function() use ($terms) {
        $rule = new BannedTermsRule();

        runRule($rule, plain('Utilize it.'), $terms + ['caseSensitive' => true]);

        // The rule is a singleton in the registry; a second call with different options must not
        // inherit the first one's configuration.
        expect(runRule($rule, plain('Utilize it.'), $terms))->toHaveCount(1);
    });
});

describe('BrandCapitalizationRule', function() {
    it('flags miscased built-in names', function() {
        $issues = runRule(new BrandCapitalizationRule(), plain('We use Github and javascript.'));

        expect($issues)->toHaveCount(2);
        expect($issues[0]->replacement)->toBe('GitHub');
    });

    it('passes correct casing', function() {
        expect(runRule(new BrandCapitalizationRule(), plain('We use GitHub and JavaScript.')))->toBe([]);
    });

    it('accepts custom canonical spellings', function() {
        $issues = runRule(new BrandCapitalizationRule(), plain('We love redpen here.'), [
            'terms' => 'RedPen',
            'useDefaults' => false,
        ]);

        expect($issues)->toHaveCount(1);
        expect($issues[0]->replacement)->toBe('RedPen');
    });

    it('can switch the built-in list off', function() {
        $issues = runRule(new BrandCapitalizationRule(), plain('We use Github.'), [
            'terms' => '',
            'useDefaults' => false,
        ]);

        expect($issues)->toBe([]);
    });

    it('leaves an all-caps line alone', function() {
        expect(runRule(new BrandCapitalizationRule(), plain('WE BUILD WITH GITHUB AND JAVASCRIPT')))->toBe([]);
    });

    it('applies to titles', function() {
        expect(runRule(new BrandCapitalizationRule(), plain('Our Github stack', false)))->toHaveCount(1);
    });
});

describe('RepeatedWordsRule', function() {
    it('finds a doubled word', function() {
        $issues = runRule(new RepeatedWordsRule(), plain('This is is a test.'));

        expect($issues)->toHaveCount(1);
        expect($issues[0]->replacement)->toBe('is');
    });

    it('allows legitimate doublings', function() {
        expect(runRule(new RepeatedWordsRule(), plain('He had had enough.')))->toBe([]);
        expect(runRule(new RepeatedWordsRule(), plain('I know that that is true.')))->toBe([]);
    });

    it('does not join words across a sentence boundary', function() {
        expect(runRule(new RepeatedWordsRule(), plain('Item one. One is first.')))->toBe([]);
    });

    it('does not join words across a line break', function() {
        expect(runRule(new RepeatedWordsRule(), plain("the\nthe")))->toBe([]);
    });

    it('ignores a repeat separated by punctuation', function() {
        expect(runRule(new RepeatedWordsRule(), plain('No, no problem at all.')))->toBe([]);
    });

    it('is case-insensitive', function() {
        expect(runRule(new RepeatedWordsRule(), plain('The the system works.')))->toHaveCount(1);
    });
});

describe('LinkTextRule', function() {
    it('flags ambiguous link text', function() {
        $issues = runRule(new LinkTextRule(), html('<a href="/a">click here</a>'));

        expect($issues)->toHaveCount(1);
    });

    it('passes descriptive link text', function() {
        expect(runRule(new LinkTextRule(), html('<a href="/a">our accessibility statement</a>')))->toBe([]);
    });

    it('flags a link with no destination', function() {
        expect(runRule(new LinkTextRule(), html('<a href="#">Our pricing page</a>')))->toHaveCount(1);
    });

    it('flags an empty link', function() {
        expect(runRule(new LinkTextRule(), html('<a href="/a"></a>')))->toHaveCount(1);
    });

    it('flags a raw URL used as link text', function() {
        expect(runRule(new LinkTextRule(), html('<a href="/a">https://example.com/page</a>')))->toHaveCount(1);
    });

    it('leaves an image-only link to the alt-text rule', function() {
        expect(runRule(new LinkTextRule(), html('<a href="/a"><img src="x.jpg" alt="A dog"></a>')))->toBe([]);
    });

    it('looks through nested markup for the link text', function() {
        expect(runRule(new LinkTextRule(), html('<a href="/a"><strong>click here</strong></a>')))->toHaveCount(1);
    });

    it('does nothing on a plain-text fragment', function() {
        expect(runRule(new LinkTextRule(), plain('<a href="#">click here</a>')))->toBe([]);
    });

    it('handles several links independently', function() {
        $issues = runRule(new LinkTextRule(), html(
            '<a href="/a">click here</a> and <a href="/b">a real description</a> and <a href="#">more</a>'
        ));

        expect($issues)->toHaveCount(2);
    });
});

describe('ImageAltRule', function() {
    it('flags a missing alt attribute', function() {
        expect(runRule(new ImageAltRule(), html('<img src="a.jpg">')))->toHaveCount(1);
    });

    it('allows an explicitly empty alt for decorative images', function() {
        expect(runRule(new ImageAltRule(), html('<img src="a.jpg" alt="">')))->toBe([]);
    });

    it('flags useless alt text', function() {
        expect(runRule(new ImageAltRule(), html('<img src="a.jpg" alt="image">')))->toHaveCount(1);
    });

    it('flags a filename as alt text', function() {
        expect(runRule(new ImageAltRule(), html('<img src="a.jpg" alt="DSC_0042.jpg">')))->toHaveCount(1);
    });

    it('passes a real description', function() {
        expect(runRule(new ImageAltRule(), html('<img src="a.jpg" alt="A dog on a beach">')))->toBe([]);
    });

    it('reads single-quoted attributes', function() {
        expect(runRule(new ImageAltRule(), html("<img src='a.jpg' alt='A dog on a beach'>")))->toBe([]);
    });
});

describe('HeadingHierarchyRule', function() {
    it('flags a skipped level', function() {
        $issues = runRule(new HeadingHierarchyRule(), html('<h2>One</h2><h4>Two</h4>'));

        expect($issues)->toHaveCount(1);
        expect($issues[0]->message)->toContain('H2');
    });

    it('passes a clean descent', function() {
        expect(runRule(new HeadingHierarchyRule(), html('<h2>One</h2><h3>Two</h3><h3>Three</h3>')))->toBe([]);
    });

    it('flags an empty heading', function() {
        expect(runRule(new HeadingHierarchyRule(), html('<h2></h2>')))->toHaveCount(1);
    });

    it('flags a duplicate heading as a notice', function() {
        $issues = runRule(new HeadingHierarchyRule(), html('<h2>Same</h2><h2>Same</h2>'));

        expect($issues)->toHaveCount(1);
        expect($issues[0]->severity)->toBe(Issue::SEVERITY_NOTICE);
    });

    it('flags an H1 in content by default', function() {
        expect(runRule(new HeadingHierarchyRule(), html('<h1>Page title</h1>')))->toHaveCount(1);
    });

    it('allows an H1 when configured to', function() {
        expect(runRule(new HeadingHierarchyRule(), html('<h1>Page title</h1>'), ['allowH1' => true, 'topLevel' => 1]))->toBe([]);
    });

    it('flags a first heading below the expected top level', function() {
        $issues = runRule(new HeadingHierarchyRule(), html('<h4>Starts too deep</h4>'), ['topLevel' => 2]);

        expect($issues)->toHaveCount(1);
    });

    it('does not use an empty heading as the baseline for the next', function() {
        // The empty H2 is reported, but the H3 that follows is a legal descent from it.
        $issues = runRule(new HeadingHierarchyRule(), html('<h2>Real</h2><h2></h2><h3>Fine</h3>'));

        expect($issues)->toHaveCount(1);
    });
});

describe('SpacingRule', function() {
    it('finds a double space', function() {
        $issues = runRule(new SpacingRule(), plain('Too  many spaces.'));

        expect($issues)->toHaveCount(1);
        expect($issues[0]->replacement)->toBe(' ');
    });

    it('finds a space before punctuation', function() {
        expect(runRule(new SpacingRule(), plain('Wait , then go.')))->toHaveCount(1);
    });

    it('finds a missing space after a comma', function() {
        expect(runRule(new SpacingRule(), plain('one,two,three')))->toHaveCount(2);
    });

    it('ignores whitespace inside tags', function() {
        expect(runRule(new SpacingRule(), html('<p class="a  b">Fine text.</p>')))->toBe([]);
    });

    it('ignores colons inside URLs', function() {
        expect(runRule(new SpacingRule(), plain('See https://example.com/a:b for details.')))->toBe([]);
    });

    it('ignores an ellipsis', function() {
        expect(runRule(new SpacingRule(), plain('Well ...maybe')))->toBe([]);
    });

    it('leaves paragraph breaks alone', function() {
        expect(runRule(new SpacingRule(), plain("One.\n\nTwo.")))->toBe([]);
    });

    it('reports offsets in source space', function() {
        expect((new SpacingRule())->worksInSourceSpace())->toBeTrue();
    });
});

describe('InclusiveTermsRule', function() {
    it('suggests neutral alternatives', function() {
        $issues = runRule(new InclusiveTermsRule(), plain('The chairman told the salesmen.'));

        expect($issues)->toHaveCount(2);
    });

    it('offers a single replacement where there is one', function() {
        $issues = runRule(new InclusiveTermsRule(), plain('The chairman spoke.'));

        expect($issues[0]->replacement)->toBe('chair');
    });

    it('applies to titles', function() {
        expect(runRule(new InclusiveTermsRule(), plain('Our chairman', false)))->toHaveCount(1);
    });

    it('respects word boundaries', function() {
        expect(runRule(new InclusiveTermsRule(), plain('The chairmanship changed.')))->toBe([]);
    });
});

describe('WeaselWordsRule', function() {
    it('flags vague intensifiers as notices', function() {
        $issues = runRule(new WeaselWordsRule(), plain('This is very good and quite fast.'));

        expect($issues)->toHaveCount(2);
        expect($issues[0]->severity)->toBe(Issue::SEVERITY_NOTICE);
    });

    it('suggests a shorter form for wordy phrases', function() {
        $issues = runRule(new WeaselWordsRule(), plain('We did it in order to save time.'));

        expect($issues[0]->replacement)->toBe('to');
    });
});

describe('PassiveVoiceRule', function() {
    it('flags a passive construction', function() {
        expect(runRule(new PassiveVoiceRule(), plain('The report was written by the team.')))->toHaveCount(1);
    });

    it('allows one adverb between the auxiliary and the participle', function() {
        expect(runRule(new PassiveVoiceRule(), plain('The bug was quickly resolved by us.')))->toHaveCount(1);
    });

    it('catches irregular participles', function() {
        expect(runRule(new PassiveVoiceRule(), plain('The decision was made by the board.')))->toHaveCount(1);
    });

    it('does not flag an ordinary adjective', function() {
        expect(runRule(new PassiveVoiceRule(), plain('She is talented and he is tired.')))->toBe([]);
    });

    it('does not flag a simple predicate', function() {
        expect(runRule(new PassiveVoiceRule(), plain('The feature is available right now.')))->toBe([]);
    });

    it('skips headings', function() {
        expect(runRule(new PassiveVoiceRule(), plain('Work Was Done')))->toBe([]);
    });

    it('ships disabled', function() {
        expect((new PassiveVoiceRule())->enabledByDefault())->toBeFalse();
    });
});

describe('SentenceLengthRule', function() {
    it('flags a sentence over the limit', function() {
        $long = 'This ' . str_repeat('long ', 20) . 'sentence never ends.';

        expect(runRule(new SentenceLengthRule(), plain($long), ['maxWords' => 10]))->toHaveCount(1);
    });

    it('passes a sentence at the limit', function() {
        expect(runRule(new SentenceLengthRule(), plain('One two three four five.'), ['maxWords' => 5]))->toBe([]);
    });

    it('skips headings', function() {
        expect(runRule(new SentenceLengthRule(), plain('A Heading With Several Words'), ['maxWords' => 2]))->toBe([]);
    });

    it('clamps a nonsense limit rather than dividing by zero', function() {
        expect(fn() => runRule(new SentenceLengthRule(), plain('A real sentence here.'), ['maxWords' => 0]))
            ->not->toThrow(Throwable::class);
    });
});

describe('GradeLevelRule', function() {
    it('ignores text under sixty words', function() {
        expect(runRule(new GradeLevelRule(), plain('Short and simple. Easy to read.'), ['maxGrade' => 1]))->toBe([]);
    });

    it('flags dense text above the target', function() {
        $dense = str_repeat('The implementation of comprehensive organizational infrastructure necessitates considerable administrative coordination throughout multiple departmental subdivisions. ', 6);

        expect(runRule(new GradeLevelRule(), plain($dense), ['maxGrade' => 8]))->toHaveCount(1);
    });

    it('passes plain text below the target', function() {
        $plain = str_repeat('The cat sat on the mat. The dog ran to the park. We had a good day. ', 6);

        expect(runRule(new GradeLevelRule(), plain($plain), ['maxGrade' => 12]))->toBe([]);
    });

    it('reports one issue for the whole fragment', function() {
        $dense = str_repeat('Comprehensive organizational infrastructure necessitates considerable administrative coordination throughout departmental subdivisions. ', 8);
        $issues = runRule(new GradeLevelRule(), plain($dense), ['maxGrade' => 6]);

        expect($issues)->toHaveCount(1);
        expect($issues[0]->length)->toBe(0);
    });
});
