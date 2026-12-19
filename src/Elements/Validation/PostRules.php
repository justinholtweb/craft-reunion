<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Elements\Validation;

use CraftCms\Cms\Element\Validation\ElementRules;
use JustinHoltWeb\Reunion\Elements\Post;
use Override;

/**
 * @extends ElementRules<Post>
 *
 * @property Post $subject
 */
class PostRules extends ElementRules
{
    /** @return array<string, mixed> */
    #[Override]
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'topicId' => ['required', 'integer'],
            'state' => ['required', 'in:'.implode(',', array_keys(Post::statuses()))],
        ];
    }
}
