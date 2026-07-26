<?php

namespace justinholtweb\redpen\events;

use justinholtweb\redpen\extractors\ExtractorInterface;
use yii\base\Event;

/**
 * Fired when RedPen assembles its extractors, so a site can teach it to read a custom field type.
 */
class RegisterExtractorsEvent extends Event
{
    /**
     * @var ExtractorInterface[] The extractors. First one whose `supports()` returns true wins, so
     *                           prepend to take precedence over a built-in.
     */
    public array $extractors = [];
}
