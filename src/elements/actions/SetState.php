<?php

declare(strict_types=1);

namespace justinholtweb\reunion\elements\actions;

use Craft;
use craft\base\ElementAction;
use craft\elements\db\ElementQueryInterface;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\Plugin;

/**
 * Approve, hold or mark as spam, from the control panel index.
 *
 * Goes through the moderation service, so the counters, Akismet feedback and the access check
 * are the same as the front end's.
 */
class SetState extends ElementAction
{
    public string $state = Topic::STATE_LIVE;

    public function getTriggerLabel(): string
    {
        return match ($this->state) {
            Topic::STATE_SPAM => Craft::t('reunion', 'Mark as spam'),
            Topic::STATE_PENDING => Craft::t('reunion', 'Hold for review'),
            default => Craft::t('reunion', 'Approve'),
        };
    }

    public function performAction(ElementQueryInterface $query): bool
    {
        $user = Craft::$app->getUser()->getIdentity();
        $moderation = Plugin::getInstance()->moderation;
        $done = 0;

        foreach ($query->status(null)->all() as $element) {
            if ($element instanceof Topic && $moderation->setTopicState($element, $this->state, $user)) {
                $done++;
            } elseif ($element instanceof Post && $moderation->setPostState($element, $this->state, $user)) {
                $done++;
            }
        }

        $this->setMessage(Craft::t('reunion', '{count, plural, =1{One item} other{# items}} updated.', ['count' => $done]));

        return true;
    }
}
