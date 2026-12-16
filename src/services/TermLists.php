<?php

namespace justinholtweb\redpen\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use justinholtweb\redpen\Log;
use justinholtweb\redpen\migrations\Install;
use justinholtweb\redpen\models\Profile;
use justinholtweb\redpen\Plugin;
use Throwable;

/**
 * Term lists that editors maintain in the database, alongside a profile's project-config lists.
 *
 * Profiles live in project config so a style guide travels between environments, but that also locks
 * them on production. Term lists change like content does — a proofer spots a term and adds it — so
 * the lists a rule opts in to (`'liveList' => true`) and the custom dictionary can also be edited here.
 * The two are merged at read time by `Profile::optionsFor()` and `Profile::dictionaryWords()`.
 */
class TermLists extends Component
{
    /** @var array<string, array<string, string>>|null Profile uid => list key => terms. */
    private ?array $lists = null;

    /**
     * Every stored list, grouped by profile uid.
     *
     * @return array<string, array<string, string>>
     */
    public function all(): array
    {
        if ($this->lists !== null) {
            return $this->lists;
        }

        try {
            $rows = (new Query())
                ->select(['profileUid', 'listKey', 'terms'])
                ->from([Install::TABLE_TERM_LISTS])
                ->all();
        } catch (Throwable) {
            // Before the migration has run there is nothing to merge; profiles still work without it.
            return $this->lists = [];
        }

        $lists = [];

        foreach ($rows as $row) {
            $lists[(string)$row['profileUid']][(string)$row['listKey']] = (string)($row['terms'] ?? '');
        }

        return $this->lists = $lists;
    }

    /**
     * @return array<string, string> List key => terms.
     */
    public function forProfile(string $profileUid): array
    {
        return $this->all()[$profileUid] ?? [];
    }

    /**
     * The lists editors can maintain, keyed by list key.
     *
     * @return array<string, array{label: string, instructions: ?string, placeholder: ?string, ruleId: ?string, option: ?string}>
     */
    public function definitions(): array
    {
        $definitions = [];

        foreach (Plugin::getInstance()->rules->all() as $rule) {
            foreach ($rule->options() as $handle => $option) {
                if (!($option['liveList'] ?? false) || ($option['type'] ?? null) !== 'multiline') {
                    continue;
                }

                $definitions[Profile::ruleListKey($rule->id(), (string)$handle)] = [
                    'label' => $rule->label(),
                    'instructions' => $option['instructions'] ?? null,
                    'placeholder' => $option['placeholder'] ?? null,
                    'ruleId' => $rule->id(),
                    'option' => (string)$handle,
                ];
            }
        }

        $definitions[Profile::DICTIONARY_LIST] = [
            'label' => Craft::t('redpen', 'Custom dictionary'),
            'instructions' => Craft::t('redpen', 'Words to treat as correctly spelled, one per line. Used by the LanguageTool and AI backends.'),
            'placeholder' => null,
            'ruleId' => null,
            'option' => null,
        ];

        return $definitions;
    }

    /**
     * Saves a profile's lists. Keys that aren't a known list are ignored; an empty list removes its row.
     *
     * @param array<string, string> $lists List key => terms.
     */
    public function save(string $profileUid, array $lists): bool
    {
        $known = $this->definitions();
        $userId = Craft::$app->getUser()->getId();

        try {
            foreach ($lists as $key => $terms) {
                if (!isset($known[$key])) {
                    continue;
                }

                $terms = $this->normalise((string)$terms);

                if ($terms === '') {
                    Db::delete(Install::TABLE_TERM_LISTS, [
                        'profileUid' => $profileUid,
                        'listKey' => $key,
                    ]);
                    continue;
                }

                Db::upsert(Install::TABLE_TERM_LISTS, [
                    'profileUid' => $profileUid,
                    'listKey' => $key,
                    'terms' => $terms,
                    'updatedById' => $userId,
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('Could not save term lists: ' . $e->getMessage());

            return false;
        } finally {
            $this->reset();
        }

        return true;
    }

    /**
     * Removes a deleted profile's lists.
     */
    public function deleteForProfile(string $profileUid): void
    {
        try {
            Db::delete(Install::TABLE_TERM_LISTS, ['profileUid' => $profileUid]);
        } catch (Throwable) {
            // No table yet means nothing to remove.
        }

        $this->reset();
    }

    public function reset(): void
    {
        $this->lists = null;
        Plugin::getInstance()->profiles->reset();
    }

    /**
     * Trims each line and drops blank ones, so the stored list matches what the rules will read.
     */
    private function normalise(string $terms): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $terms) ?: [];

        return implode("\n", array_values(array_filter(array_map('trim', $lines), fn($line) => $line !== '')));
    }
}
