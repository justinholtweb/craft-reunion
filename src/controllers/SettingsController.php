<?php

declare(strict_types=1);

namespace justinholtweb\reunion\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\reunion\models\Settings;
use justinholtweb\reunion\Plugin;
use yii\web\Response;

/**
 * Plugin settings. Admin only, and only where admin changes are allowed — they are project config.
 */
class SettingsController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();
        $this->requireAdmin(false);

        return true;
    }

    public function actionEdit(?Settings $settings = null): Response
    {
        $plugin = Plugin::getInstance();
        $volumes = [['label' => Craft::t('reunion', 'None (attachments off)'), 'value' => '']];

        foreach (Craft::$app->getVolumes()->getAllVolumes() as $volume) {
            $volumes[] = ['label' => $volume->name, 'value' => $volume->uid];
        }

        return $this->renderTemplate('reunion/settings/_index', [
            'settings' => $settings ?? $plugin->getSettings(),
            'isPro' => $plugin->isPro(),
            'volumes' => $volumes,
            'readOnly' => !Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
            'reactionChoices' => Settings::REACTION_EMOJI,
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requireAdmin(true);

        $plugin = Plugin::getInstance();
        $posted = (array)$this->request->getBodyParam('settings', []);
        $settings = new Settings($plugin->getSettings()->toArray());
        $known = array_flip($settings->attributes());
        $values = [];

        // Only known attributes, each cast to the type its property declares: CP number fields
        // post '' when cleared, and assigning that to an int property is a TypeError.
        foreach ($posted as $name => $value) {
            if (!isset($known[$name])) {
                continue;
            }

            $type = (new \ReflectionProperty(Settings::class, $name))->getType();
            $typeName = $type instanceof \ReflectionNamedType ? $type->getName() : 'string';

            if (is_array($value)) {
                $value = $name === 'reactions' ? implode(',', array_filter(array_map('strval', $value))) : null;
            }

            $values[$name] = match ($typeName) {
                'int' => $value === '' || $value === null ? $settings->$name : (int)$value,
                'bool' => (bool)$value,
                'string' => (string)$value,
                default => $value === '' ? null : $value,
            };
        }

        $settings->setAttributes($values, false);

        if (!$settings->validate()) {
            Craft::$app->getSession()->setError(Craft::t('reunion', 'Couldn’t save the settings.'));
            Craft::$app->getUrlManager()->setRouteParams(['settings' => $settings]);

            return null;
        }

        Craft::$app->getPlugins()->savePluginSettings($plugin, $settings->toArray());

        return $this->asSuccess(Craft::t('reunion', 'Settings saved.'), [], 'reunion/settings');
    }
}
