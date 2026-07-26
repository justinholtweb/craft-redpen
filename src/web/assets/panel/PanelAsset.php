<?php

namespace justinholtweb\redpen\web\assets\panel;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;

/**
 * The review panel's JavaScript and styles.
 *
 * No build step and no external dependencies — the panel is plain JS against Craft's own jQuery and
 * `Craft.sendActionRequest`, which is what keeps it working under a strict CSP and on offline installs.
 */
class PanelAsset extends AssetBundle
{
    public $sourcePath = __DIR__ . '/dist';

    public $depends = [
        CpAsset::class,
    ];

    public $js = [
        'panel.js',
    ];

    public $css = [
        'panel.css',
    ];
}
