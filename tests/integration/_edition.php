<?php

// Switch Reunion's persisted edition: php _edition.php lite|pro
require '/var/www/html/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
$edition = $argv[1] ?? 'lite';
Craft::$app->getPlugins()->switchEdition('reunion', $edition);
$pc = Craft::$app->getProjectConfig();
$pc->saveModifiedConfigData();
$pc->writeYamlFiles(true);
echo 'reunion edition: ' . $pc->get('plugins.reunion.edition', true) . "\n";
