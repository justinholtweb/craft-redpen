<?php

declare(strict_types=1);

use justinholtweb\redpen\models\Profile;
use justinholtweb\redpen\rules\terminology\BannedTermsRule;
use justinholtweb\redpen\rules\terminology\BrandCapitalizationRule;
use justinholtweb\redpen\rules\typography\SpacingRule;

/**
 * A profile with BannedTermsRule's project-config list set to $terms.
 */
function profileWithBannedTerms(mixed $terms, array $liveLists = []): Profile
{
    $profile = new Profile();
    $profile->rules = [
        'terminology.banned-terms' => [
            'enabled' => true,
            'severity' => 'warning',
            'options' => ['terms' => $terms, 'caseSensitive' => false],
        ],
    ];
    $profile->liveLists = $liveLists;

    return $profile;
}

describe('Profile live term lists', function() {
    $key = Profile::ruleListKey('terminology.banned-terms', 'terms');

    it('leaves options alone when there is no live list', function() {
        $options = profileWithBannedTerms("utilize => use")->optionsFor(new BannedTermsRule());

        expect($options['terms'])->toBe('utilize => use');
    });

    it('appends live terms to the project-config list', function() use ($key) {
        $rule = new BannedTermsRule();
        $profile = profileWithBannedTerms("utilize => use", [$key => "synergy\nleverage => use"]);

        expect($profile->optionsFor($rule)['terms'])->toBe("utilize => use\nsynergy\nleverage => use");

        $issues = runRule($rule, plain('We utilize synergy to leverage it.'), $profile->optionsFor($rule));
        expect(array_map(fn($i) => $i->flaggedText(), $issues))->toBe(['utilize', 'synergy', 'leverage']);
    });

    it('uses the live list alone when project config has none', function() use ($key) {
        $options = profileWithBannedTerms('', [$key => 'synergy'])->optionsFor(new BannedTermsRule());

        expect($options['terms'])->toBe('synergy');
    });

    it('lets a live entry override the same project-config term', function() use ($key) {
        $rule = new BannedTermsRule();
        $profile = profileWithBannedTerms("utilize => use", [$key => 'utilize => employ']);

        $issues = runRule($rule, plain('We utilize it.'), $profile->optionsFor($rule));

        expect($issues[0]->replacement)->toBe('employ');
    });

    it('flattens a hand-edited project-config map before appending', function() use ($key) {
        $profile = profileWithBannedTerms(['utilize' => 'use', 'synergy' => null], [$key => 'leverage']);

        expect($profile->optionsFor(new BannedTermsRule())['terms'])->toBe("utilize => use\nsynergy\nleverage");
    });

    it('applies a live list even when the rule has no stored config', function() {
        $profile = new Profile();
        $profile->liveLists = [Profile::ruleListKey('terminology.brand-capitalization', 'terms') => 'RedPen'];

        $rule = new BrandCapitalizationRule();
        $issues = runRule($rule, plain('Try Redpen today.'), $profile->optionsFor($rule));

        expect($issues)->toHaveCount(1);
        expect($issues[0]->replacement)->toBe('RedPen');
    });

    it('ignores live lists for options that have not opted in', function() {
        $profile = new Profile();
        $profile->liveLists = [Profile::ruleListKey('typography.spacing', 'anything') => 'x'];

        expect($profile->optionsFor(new SpacingRule()))->toBe([]);
    });

    it('merges the live dictionary with the project-config one', function() {
        $profile = new Profile();
        $profile->dictionary = "Craft\nDDEV";
        $profile->liveLists = [Profile::DICTIONARY_LIST => "Formie\nCraft"];

        expect($profile->dictionaryWords())->toBe(['Craft', 'DDEV', 'Formie']);
    });
});
