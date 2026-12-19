<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Elements\Actions;

use CraftCms\Cms\Element\Actions\ElementAction;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Reunion;
use Override;

use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * Approve, hold or mark as spam, from the control panel index.
 *
 * Goes through the moderation service, so the counters, Akismet feedback and the access check
 * are the same as the front end's.
 */
class SetState extends ElementAction
{
    public string $state = Topic::STATE_LIVE;

    #[Override]
    public function getTriggerLabel(): string
    {
        return match ($this->state) {
            Topic::STATE_SPAM => t('Mark as spam', category: 'reunion'),
            Topic::STATE_PENDING => t('Hold for review', category: 'reunion'),
            default => t('Approve', category: 'reunion'),
        };
    }

    #[Override]
    public function getTriggerId(): string
    {
        return parent::getTriggerId().'-'.$this->state;
    }

    #[Override]
    public function performAction(ElementQueryInterface $query): bool
    {
        $user = currentUserElement();
        $moderation = Reunion::getInstance()->moderation;
        $done = 0;

        foreach ($query->status(null)->all() as $element) {
            if ($element instanceof Topic && $moderation->setTopicState($element, $this->state, $user)) {
                $done++;
            } elseif ($element instanceof Post && $moderation->setPostState($element, $this->state, $user)) {
                $done++;
            }
        }

        $this->setMessage(t('{count, plural, =1{One item} other{# items}} updated.', ['count' => $done], category: 'reunion'));

        return true;
    }
}
