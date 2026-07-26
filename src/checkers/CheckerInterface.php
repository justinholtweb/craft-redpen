<?php

namespace justinholtweb\redpen\checkers;

use justinholtweb\redpen\models\Issue;
use justinholtweb\redpen\models\Profile;
use justinholtweb\redpen\text\Fragment;

/**
 * A validation backend.
 *
 * RedPen ships three: the local rule engine, a self-hosted LanguageTool server, and an LLM. They are
 * interchangeable from the engine's point of view — each takes fragments and returns issues.
 */
interface CheckerInterface
{
    /**
     * Stable handle, matching the `Settings::BACKEND_*` constants.
     */
    public function handle(): string;

    public function label(): string;

    /**
     * Whether this backend can run right now — credentials present, endpoint reachable, edition allows it.
     *
     * A backend that returns false is skipped silently rather than erroring, so an unconfigured
     * LanguageTool endpoint never breaks a check that the rule engine could have answered.
     */
    public function isAvailable(): bool;

    /**
     * Why the backend is unavailable, for the settings screen. Null when it is available.
     */
    public function unavailableReason(): ?string;

    /**
     * Checks fragments and returns issues bound to them.
     *
     * @param Fragment[] $fragments
     * @return Issue[]
     */
    public function check(array $fragments, Profile $profile): array;
}
