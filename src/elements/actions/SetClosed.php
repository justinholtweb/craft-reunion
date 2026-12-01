<?php

declare(strict_types=1);

namespace justinholtweb\reunion\elements\actions;

use Craft;
use craft\base\ElementAction;
use craft\elements\db\ElementQueryInterface;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\Plugin;

/** Close or reopen topics from the control panel index. */
class SetClosed extends ElementAction
{
    public bool $closed = true;

    public function getTriggerLabel(): string
    {
        return $this->closed ? Craft::t('reunion', 'Close') : Craft::t('reunion', 'Reopen');
    }

    public function performAction(ElementQueryInterface $query): bool
    {
        $user = Craft::$app->getUser()->getIdentity();
        $done = 0;

        foreach ($query->status(null)->all() as $topic) {
            if ($topic instanceof Topic && Plugin::getInstance()->moderation->setClosed($topic, $this->closed, $user)) {
                $done++;
            }
        }

        $this->setMessage(Craft::t('reunion', '{count, plural, =1{One topic} other{# topics}} updated.', ['count' => $done]));

        return true;
    }
}
