<?php

namespace justinholtweb\redpen\services;

use craft\base\Component;
use justinholtweb\redpen\checkers\CheckerInterface;
use justinholtweb\redpen\checkers\LanguageToolChecker;
use justinholtweb\redpen\checkers\LlmChecker;
use justinholtweb\redpen\checkers\RuleEngineChecker;
use justinholtweb\redpen\events\RegisterCheckersEvent;
use justinholtweb\redpen\models\Settings;
use justinholtweb\redpen\Plugin;

/**
 * The validation backends.
 *
 * The rule engine is always registered. The network-backed checkers register too, but report themselves
 * unavailable until they are configured and the edition allows them — so an unconfigured endpoint is
 * skipped rather than raised as an error.
 */
class Checkers extends Component
{
    /**
     * @event RegisterCheckersEvent Fired when the backend set is assembled.
     */
    public const EVENT_REGISTER_CHECKERS = 'registerCheckers';

    /** @var array<string, CheckerInterface>|null */
    private ?array $checkers = null;

    /**
     * @return array<string, CheckerInterface>
     */
    public function all(): array
    {
        if ($this->checkers !== null) {
            return $this->checkers;
        }

        $event = new RegisterCheckersEvent([
            'checkers' => [
                new RuleEngineChecker(),
                new LanguageToolChecker(),
                new LlmChecker(),
            ],
        ]);

        $this->trigger(self::EVENT_REGISTER_CHECKERS, $event);

        $keyed = [];

        foreach ($event->checkers as $checker) {
            if ($checker instanceof CheckerInterface) {
                $keyed[$checker->handle()] = $checker;
            }
        }

        return $this->checkers = $keyed;
    }

    public function get(string $handle): ?CheckerInterface
    {
        return $this->all()[$handle] ?? null;
    }

    /**
     * The backends that should run, in configured order.
     *
     * Ordering comes from settings rather than registration, because the rule engine should report
     * before an LLM does — local findings are instant and free, and the editor sees them first.
     *
     * @return CheckerInterface[]
     */
    public function enabled(): array
    {
        /** @var Settings $settings */
        $settings = Plugin::getInstance()->getSettings();
        $enabled = [];

        foreach ($settings->getEffectiveBackends() as $handle) {
            $checker = $this->get($handle);

            if ($checker !== null && $checker->isAvailable()) {
                $enabled[] = $checker;
            }
        }

        // The rule engine is the floor. If configuration has left nothing enabled, still run it rather
        // than silently reporting a clean entry.
        if ($enabled === []) {
            $fallback = $this->get(Settings::BACKEND_RULES);

            if ($fallback !== null) {
                $enabled[] = $fallback;
            }
        }

        return $enabled;
    }

    public function reset(): void
    {
        $this->checkers = null;
    }
}
