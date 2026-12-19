<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Elements\Validation;

use CraftCms\Cms\Element\Validation\ElementRules;
use JustinHoltWeb\Reunion\Elements\Topic;
use Override;

/**
 * @extends ElementRules<Topic>
 *
 * @property Topic $subject
 */
class TopicRules extends ElementRules
{
    /** @return array<string, mixed> */
    #[Override]
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'forumId' => ['required', 'integer'],
            'state' => ['required', 'in:'.implode(',', array_keys(Topic::statuses()))],
            'stickiness' => ['integer', 'in:'.implode(',', [Topic::STICKY_NONE, Topic::STICKY_FORUM, Topic::STICKY_GLOBAL])],
        ];
    }
}
