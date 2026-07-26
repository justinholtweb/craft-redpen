<?php

namespace justinholtweb\redpen\events;

use justinholtweb\redpen\rules\RuleInterface;
use yii\base\Event;

/**
 * Fired when RedPen assembles its rule library, so other plugins and modules can add their own.
 */
class RegisterRulesEvent extends Event
{
    /**
     * @var RuleInterface[] The rules. Append to add; replace an id to override a built-in rule.
     */
    public array $rules = [];
}
