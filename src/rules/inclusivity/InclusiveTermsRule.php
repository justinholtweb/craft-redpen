<?php

namespace justinholtweb\redpen\rules\inclusivity;

use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\rules\PhraseRule;

/**
 * Suggests neutral alternatives to gendered, ableist and dated terms.
 *
 * Scoped deliberately narrowly: every entry here is a term with a well-established neutral equivalent
 * that reads at least as well. Contested or context-dependent language is left out — a rule that argues
 * with the writer gets switched off, and takes the uncontroversial catches with it.
 */
class InclusiveTermsRule extends PhraseRule
{
    public function id(): string
    {
        return 'inclusivity.terms';
    }

    public function label(): string
    {
        return 'Inclusive language';
    }

    public function description(): string
    {
        return 'Suggests neutral alternatives to gendered job titles, ableist metaphors and dated terms.';
    }

    public function category(): string
    {
        return Issue::CATEGORY_INCLUSIVITY;
    }

    /**
     * Word-level, so it applies to titles and labels as much as to body copy — a gendered job title in
     * a page heading is the most visible place to get this wrong.
     */
    public function prosePartOnly(): bool
    {
        return false;
    }

    protected function phrases(): array
    {
        return [
            // Gendered occupational terms with settled neutral forms.
            'chairman' => 'chair',
            'chairwoman' => 'chair',
            'businessman' => 'businessperson',
            'businessmen' => 'businesspeople',
            'salesman' => 'salesperson',
            'salesmen' => 'salespeople',
            'spokesman' => 'spokesperson',
            'spokeswoman' => 'spokesperson',
            'policeman' => 'police officer',
            'policemen' => 'police officers',
            'fireman' => 'firefighter',
            'firemen' => 'firefighters',
            'mailman' => 'postal worker',
            'stewardess' => 'flight attendant',
            'waitress' => 'server',
            'manpower' => 'workforce|staffing',
            'man-hours' => 'work hours|person-hours',
            'manmade' => 'artificial|synthetic',
            'man-made' => 'artificial|synthetic',
            'mankind' => 'humanity|humankind',
            'freshman' => 'first-year student',
            'middleman' => 'intermediary',
            'workmanship' => 'craftsmanship|quality of work',

            // Ableist metaphors used to mean "inadequate" or "irrational".
            'crazy' => 'surprising|remarkable',
            'insane' => 'extraordinary|remarkable',
            'lame' => 'weak|unconvincing',
            'crippled' => 'disabled|impaired',
            'dumb' => 'silent|unwise',
            'tone deaf' => 'insensitive',
            'blind spot' => 'gap|oversight',
            'falls on deaf ears' => 'is ignored',
            'turn a blind eye' => 'ignore',

            // Terms replaced across the industry.
            'blacklist' => 'blocklist|denylist',
            'whitelist' => 'allowlist',
            'master/slave' => 'primary/replica',
            'sanity check' => 'quick check|validation',
            'grandfathered' => 'legacy|pre-existing',
            'guys' => 'everyone|folks|team',

            // Person-first phrasing.
            'the disabled' => 'disabled people',
            'the blind' => 'blind people',
            'the deaf' => 'deaf people',
            'wheelchair-bound' => 'wheelchair user',
            'confined to a wheelchair' => 'uses a wheelchair',
            'suffers from' => 'has|lives with',
            'normal person' => 'person without a disability',
        ];
    }

    protected function messageTemplate(): string
    {
        return '“{phrase}” — consider “{suggestion}”.';
    }
}
