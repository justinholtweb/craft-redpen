<?php

namespace justinholtweb\redpen;

use Craft;

/**
 * Logging that degrades to a no-op when there is no Craft application.
 *
 * RedPen's rule library and checkers are deliberately usable — and testable — without booting Craft.
 * A bare `Craft::warning()` inside them breaks that: the class is not autoloadable on its own, so the
 * error-handling paths (a rule that throws, a model returning unparseable JSON) become the one thing
 * the suite cannot reach. Routing through here keeps those paths exercisable.
 */
final class Log
{
    public static function warning(string $message): void
    {
        self::write('warning', $message);
    }

    public static function error(string $message): void
    {
        self::write('error', $message);
    }

    public static function info(string $message): void
    {
        self::write('info', $message);
    }

    private static function write(string $level, string $message): void
    {
        if (!class_exists(Craft::class) || Craft::$app === null) {
            return;
        }

        match ($level) {
            'error' => Craft::error($message, Plugin::LOG_CATEGORY),
            'info' => Craft::info($message, Plugin::LOG_CATEGORY),
            default => Craft::warning($message, Plugin::LOG_CATEGORY),
        };
    }
}
