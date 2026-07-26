<?php

namespace justinholtweb\redpen\jobs;

use Craft;
use craft\queue\BaseJob;
use justinholtweb\redpen\Plugin;

/**
 * Runs a site-wide audit on the queue.
 */
class AuditJob extends BaseJob
{
    public int $auditId = 0;

    public function execute($queue): void
    {
        Plugin::getInstance()->audits->run($this->auditId, function(int $done, int $total) use ($queue) {
            $this->setProgress(
                $queue,
                $total > 0 ? $done / $total : 1,
                Craft::t('redpen', '{done} of {total} entries', ['done' => $done, 'total' => $total]),
            );
        });
    }

    protected function defaultDescription(): ?string
    {
        return Craft::t('redpen', 'Auditing content with RedPen');
    }
}
