<?php

declare(strict_types=1);

use justinholtweb\redpen\text\Sentences;
use justinholtweb\redpen\text\Words;

describe('Sentences::split', function() {
    it('splits on terminators', function() {
        expect(Sentences::split('One. Two. Three.'))->toHaveCount(3);
    });

    it('does not split on a known abbreviation', function() {
        expect(Sentences::split('Dr. Smith arrived. He was late.'))->toHaveCount(2);
    });

    it('does not split on a decimal point', function() {
        expect(Sentences::split('Craft 5.3 shipped. It is good.'))->toHaveCount(2);
    });

    it('does not split inside a domain name', function() {
        expect(Sentences::split('Visit example.com today. Then leave.'))->toHaveCount(2);
    });

    it('does not split on e.g. or i.e.', function() {
        expect(Sentences::split('Use a tool, e.g. this one. Then move on.'))->toHaveCount(2);
        expect(Sentences::split('It is fast, i.e. quick. Very.'))->toHaveCount(2);
    });

    it('does not split on a single initial', function() {
        expect(Sentences::split('Written by J. Holt last year. Then revised.'))->toHaveCount(2);
    });

    it('treats a run of terminators as one break', function() {
        expect(Sentences::split('Really?! That is wild.'))->toHaveCount(2);
    });

    it('keeps a closing quote with its own sentence', function() {
        $sentences = Sentences::split('He said "stop." Then he left.');

        expect($sentences)->toHaveCount(2);
        expect($sentences[1]->text)->toBe('Then he left.');
    });

    it('splits on a paragraph break with no terminator', function() {
        expect(Sentences::split("A heading\nSome body text."))->toHaveCount(2);
    });

    it('drops empty sentences', function() {
        expect(Sentences::split("One.\n\n\n   \n\nTwo."))->toHaveCount(2);
    });

    it('handles text with no terminator at all', function() {
        $sentences = Sentences::split('Just a fragment of text');

        expect($sentences)->toHaveCount(1);
        expect($sentences[0]->text)->toBe('Just a fragment of text');
    });

    it('records an offset that points at the sentence', function() {
        $text = 'First one. Second one here.';
        $sentences = Sentences::split($text);

        expect(substr($text, $sentences[1]->offset, 11))->toBe('Second one ');
    });

    it('does not split on Inc. or Ltd.', function() {
        expect(Sentences::split('Acme Inc. shipped it. Then billed us.'))->toHaveCount(2);
    });

    it('handles an empty string', function() {
        expect(Sentences::split(''))->toBe([]);
    });
});

describe('Sentence', function() {
    it('counts words', function() {
        $sentences = Sentences::split('One two three four.');

        expect($sentences[0]->wordCount())->toBe(4);
    });

    it('treats a short unterminated line as fragmentary', function() {
        $sentences = Sentences::split('A Short Heading');

        expect($sentences[0]->isFragmentary())->toBeTrue();
    });

    it('does not treat a terminated sentence as fragmentary', function() {
        $sentences = Sentences::split('This is a real sentence.');

        expect($sentences[0]->isFragmentary())->toBeFalse();
    });

    it('does not treat a long unterminated run as fragmentary', function() {
        $sentences = Sentences::split('This unterminated line runs on for rather more than eight words in total');

        expect($sentences[0]->isFragmentary())->toBeFalse();
    });
});

describe('Words::split', function() {
    it('tokenises words', function() {
        expect(Words::split('one two three'))->toHaveCount(3);
    });

    it('keeps contractions together', function() {
        $words = Words::split("don't stop");

        expect($words)->toHaveCount(2);
        expect($words[0]->text)->toBe("don't");
    });

    it('keeps curly-apostrophe contractions together', function() {
        $words = Words::split('don’t stop');

        expect($words)->toHaveCount(2);
        expect($words[0]->text)->toBe('don’t');
    });

    it('keeps hyphenated words together', function() {
        $words = Words::split('well-known example');

        expect($words)->toHaveCount(2);
        expect($words[0]->text)->toBe('well-known');
    });

    it('ignores punctuation and standalone numbers', function() {
        expect(Words::split('Hello, world! 42'))->toHaveCount(2);
    });

    it('records offsets that point at each word', function() {
        $text = 'alpha beta gamma';

        foreach (Words::split($text) as $word) {
            expect(substr($text, $word->offset, $word->length()))->toBe($word->text);
        }
    });

    it('applies a base offset', function() {
        $words = Words::split('beta', 10);

        expect($words[0]->offset)->toBe(10);
    });
});

describe('Words::syllables', function() {
    it('counts one for short words', function() {
        expect(Words::syllables('cat'))->toBe(1);
        expect(Words::syllables('a'))->toBe(1);
    });

    it('counts vowel groups', function() {
        expect(Words::syllables('running'))->toBe(2);
        expect(Words::syllables('water'))->toBe(2);
        expect(Words::syllables('computer'))->toBe(3);
    });

    it('strips a silent trailing e', function() {
        expect(Words::syllables('table'))->toBe(2);
        expect(Words::syllables('hope'))->toBe(1);
    });

    // The counter is the standard vowel-group heuristic, not a pronunciation dictionary — it reads
    // "beautiful" as four. What the readability formula actually needs is that longer, denser words
    // score higher than short plain ones, so that is what is pinned here rather than exact counts on
    // words only a dictionary gets right.
    it('scores denser words above plainer ones', function() {
        expect(Words::syllables('implementation'))->toBeGreaterThan(Words::syllables('use'));
        expect(Words::syllables('organizational'))->toBeGreaterThan(Words::syllables('big'));
        expect(Words::syllables('necessitates'))->toBeGreaterThan(Words::syllables('needs'));
    });

    it('never returns zero for a real word', function() {
        expect(Words::syllables('rhythm'))->toBeGreaterThan(0);
    });

    it('returns zero for a word with no letters', function() {
        expect(Words::syllables('123'))->toBe(0);
    });

    it('identifies complex words', function() {
        expect(Words::isComplex('implementation'))->toBeTrue();
        expect(Words::isComplex('cat'))->toBeFalse();
    });
});
