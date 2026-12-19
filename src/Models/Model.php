<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Models;

use CraftCms\Cms\Component\Component;

/**
 * Base for Reunion's models.
 *
 * Craft 6 validates components with Laravel rules (`getRules()`). The checks that need the rest
 * of the forum tree — "that handle is taken", "a forum can't move inside itself" — don't fit a
 * rule string, so they live in `checks()`, which runs after the rules on every full `validate()`.
 */
abstract class Model extends Component
{
    public function validate(array|string|null $attributeNames = null, bool $clearErrors = true, bool $throw = false): bool
    {
        parent::validate($attributeNames, $clearErrors);

        if ($attributeNames === null) {
            $this->checks();
        }

        return $this->errors()->isEmpty();
    }

    public function addError(string $attribute, string $message): void
    {
        $this->errors()->add($attribute, $message);
    }

    public function hasErrors(?string $attribute = null): bool
    {
        return $attribute === null ? $this->errors()->isNotEmpty() : $this->errors()->has($attribute);
    }

    /**
     * @return array<string, list<string>>|list<string>
     */
    public function getErrors(?string $attribute = null): array
    {
        return $attribute === null ? $this->errors()->getMessages() : $this->errors()->get($attribute);
    }

    public function getFirstError(string $attribute): ?string
    {
        $first = $this->errors()->first($attribute);

        return $first === '' ? null : $first;
    }

    /**
     * Cross-field validation, run after the rules. Report problems with `addError()`.
     */
    protected function checks(): void {}
}
