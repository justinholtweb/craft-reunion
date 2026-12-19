<?php

declare(strict_types=1);

use JustinHoltWeb\Reunion\Tests\TestCase;

/*
 | Every suite runs on a real Craft 6 install with Reunion installed through its own install
 | migration, on in-memory SQLite (CraftCms\Cms\Plugin\Testing\PluginTestCase), each test in a
 | rolled-back transaction, so nothing touches a shared database.
 */
uses(TestCase::class)->in('Unit', 'Feature');
