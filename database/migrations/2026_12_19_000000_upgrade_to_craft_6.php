<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\Reunion\Support\LegacyClassMap;

/**
 * Brings a Reunion 5 install onto Reunion 6.
 *
 * Reunion's classes moved from `justinholtweb\reunion\…` to `JustinHoltWeb\Reunion\…`. Craft
 * stores class names in `elements.type` (every topic and post) and in project config (element
 * source settings, keyed by class), so each is rewritten. Forum configuration, settings and every
 * table keep their names and shapes.
 *
 * Only what still names a Reunion 5 class changes, so running it again does nothing, and on a
 * fresh install there is nothing to change.
 */
return new class extends Migration
{
    public function up(): void
    {
        $renamed = 0;

        foreach (LegacyClassMap::MAP as $old => $new) {
            $renamed += DB::table(Table::ELEMENTS)->where('type', $old)->update(['type' => $new]);
        }

        $projectConfig = app(ProjectConfig::class);
        $muteEvents = $projectConfig->muteEvents;
        $projectConfig->muteEvents = true;

        try {
            foreach ((array) $projectConfig->get() as $key => $config) {
                $updated = LegacyClassMap::replace($config);

                if ($updated !== $config) {
                    $projectConfig->set((string) $key, $updated, 'Rename Reunion classes for Craft 6');
                    $renamed++;
                }
            }

            $projectConfig->saveModifiedConfigData();
        } finally {
            $projectConfig->muteEvents = $muteEvents;
        }

        if ($renamed > 0) {
            Log::info("Reunion: renamed Reunion 5 class names in {$renamed} places.");
        }
    }

    public function down(): void {}
};
