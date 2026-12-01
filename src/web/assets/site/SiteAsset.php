<?php

declare(strict_types=1);

namespace justinholtweb\reunion\web\assets\site;

use craft\web\AssetBundle;

/** The default front-end stylesheet and the progressive-enhancement script. No build step. */
class SiteAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist';
        $this->css = ['reunion.css'];
        $this->js = ['reunion.js'];
        $this->jsOptions = ['defer' => true];

        parent::init();
    }
}
