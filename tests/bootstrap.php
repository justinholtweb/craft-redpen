<?php

declare(strict_types=1);

/**
 * Test bootstrap.
 *
 * The suite deliberately runs without booting Craft. RedPen's text layer and
 * rule library are plain PHP over plain value objects, and the network backends
 * sit behind an HTTP interface — so everything that carries real logic can be
 * exercised in milliseconds, with no database and no application.
 *
 * The parts that genuinely need Craft (extractors reading field values,
 * project-config profile storage, save-time validation) are covered by
 * integration runs against the plugin-testing harness instead, because faking
 * an element well enough to be meaningful costs more than it proves.
 */

require_once __DIR__ . '/../vendor/autoload.php';

// Yii2 is not autoloadable on its own — Yii.php registers the class map, the DI
// container and the `Yii` alias. Craft normally does this during its bootstrap;
// tests that touch Craft base classes (the settings and profile models, which
// extend craft\base\Model) need it so Yii's validators can be instantiated.
require_once __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

ini_set('date.timezone', 'UTC');
date_default_timezone_set('UTC');
