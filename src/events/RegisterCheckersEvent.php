<?php

namespace justinholtweb\redpen\events;

use justinholtweb\redpen\checkers\CheckerInterface;
use yii\base\Event;

/**
 * Fired when RedPen assembles its validation backends, so a site can add its own.
 */
class RegisterCheckersEvent extends Event
{
    /**
     * @var CheckerInterface[] The backends, keyed by handle once registered. Reusing a handle replaces
     *                         the built-in backend of that name.
     */
    public array $checkers = [];
}
