<?php

namespace justinholtweb\redpen\rules\style;

use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\rules\PhraseRule;

/**
 * Flags vague qualifiers that weaken a claim without adding information.
 *
 * "Very fast" tells the reader nothing that "fast" did not. Ships as a notice rather than a warning,
 * because these are judgement calls and a wall of warnings on day one trains people to ignore RedPen.
 */
class WeaselWordsRule extends PhraseRule
{
    public function id(): string
    {
        return 'style.weasel-words';
    }

    public function label(): string
    {
        return 'Weasel words';
    }

    public function description(): string
    {
        return 'Flags vague intensifiers and hedges — “very”, “quite”, “a number of” — that take up '
            . 'space without adding meaning.';
    }

    public function category(): string
    {
        return Issue::CATEGORY_STYLE;
    }

    public function defaultSeverity(): string
    {
        return Issue::SEVERITY_NOTICE;
    }

    protected function phrases(): array
    {
        return [
            'very' => null,
            'really' => null,
            'quite' => null,
            'rather' => null,
            'somewhat' => null,
            'fairly' => null,
            'pretty much' => null,
            'basically' => null,
            'essentially' => null,
            'actually' => null,
            'literally' => null,
            'simply' => null,
            'just' => null,
            'obviously' => null,
            'clearly' => null,
            'of course' => null,
            'a number of' => 'several|many',
            'a variety of' => 'several|many',
            'a lot of' => 'many|much',
            'lots of' => 'many|much',
            'kind of' => null,
            'sort of' => null,
            'in order to' => 'to',
            'due to the fact that' => 'because',
            'in the event that' => 'if',
            'at this point in time' => 'now',
            'for all intents and purposes' => null,
            'it should be noted that' => null,
            'needless to say' => null,
        ];
    }

    protected function bareMessageTemplate(): string
    {
        return '“{phrase}” weakens the sentence — consider cutting it.';
    }

    protected function messageTemplate(): string
    {
        return '“{phrase}” is wordy — consider “{suggestion}”.';
    }
}
