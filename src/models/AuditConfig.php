<?php

namespace justinholtweb\redpen\models;

use craft\base\Model;

/**
 * What one audit run should cover.
 */
class AuditConfig extends Model
{
    /**
     * @var int|null Site to audit. Null audits every site.
     */
    public ?int $siteId = null;

    /**
     * @var string[] Section handles to include. Empty means all sections.
     */
    public array $sections = [];

    /**
     * @var string|null Pin every element to this profile instead of resolving per element.
     *
     * Null is the useful default: it makes a run reflect the site's own per-section assignments.
     * Pinning is for answering "what would this profile say about everything?"
     */
    public ?string $profileHandle = null;

    /**
     * @var int|null Cap on elements checked, for a quick sample of a large site.
     */
    public ?int $limit = null;

    public function defineRules(): array
    {
        return [
            [['siteId', 'limit'], 'integer', 'min' => 1],
            [['profileHandle'], 'string'],
            [['sections'], 'safe'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(array $fields = [], array $expand = [], $recursive = true): array
    {
        return [
            'siteId' => $this->siteId,
            'sections' => $this->sections,
            'profileHandle' => $this->profileHandle,
            'limit' => $this->limit,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self([
            'siteId' => isset($data['siteId']) ? (int)$data['siteId'] : null,
            // Craft's checkbox groups post a hidden empty value, so an all-unchecked list
            // arrives as `['']`. Left in, it becomes `section([''])`, which matches nothing
            // and aborts the query — the opposite of the documented "leave all unchecked to
            // audit every section".
            'sections' => is_array($data['sections'] ?? null)
                ? array_values(array_filter($data['sections'], static fn($h) => is_string($h) && $h !== ''))
                : [],
            'profileHandle' => ($data['profileHandle'] ?? null) ?: null,
            'limit' => isset($data['limit']) && $data['limit'] !== null ? (int)$data['limit'] : null,
        ]);
    }
}
