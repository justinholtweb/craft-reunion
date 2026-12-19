<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Elements\Actions;

use CraftCms\Cms\Element\Actions\ElementAction;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Reunion;
use Override;

use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/** Close or reopen topics from the control panel index. */
class SetClosed extends ElementAction
{
    public bool $closed = true;

    #[Override]
    public function getTriggerLabel(): string
    {
        return $this->closed ? t('Close', category: 'reunion') : t('Reopen', category: 'reunion');
    }

    #[Override]
    public function getTriggerId(): string
    {
        return parent::getTriggerId().'-'.($this->closed ? 'close' : 'reopen');
    }

    #[Override]
    public function performAction(ElementQueryInterface $query): bool
    {
        $user = currentUserElement();
        $done = 0;

        foreach ($query->status(null)->all() as $topic) {
            if ($topic instanceof Topic && Reunion::getInstance()->moderation->setClosed($topic, $this->closed, $user)) {
                $done++;
            }
        }

        $this->setMessage(t('{count, plural, =1{One topic} other{# topics}} updated.', ['count' => $done], category: 'reunion'));

        return true;
    }
}
