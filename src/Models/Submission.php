<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Models;

use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;

/** The outcome of a front-end write: what was made, what state it landed in, or what was wrong. */
final class Submission
{
    public ?Topic $topic = null;

    public ?Post $post = null;

    /** live, pending or spam */
    public string $state = 'live';

    /** @var array<string, list<string>> field => messages */
    public array $errors = [];

    /** A message for the whole form (a throttle, a refusal). */
    public ?string $refusal = null;

    public function getIsOk(): bool
    {
        return $this->errors === [] && $this->refusal === null;
    }

    public function fail(string $field, string $message): self
    {
        $this->errors[$field][] = $message;

        return $this;
    }

    public function getIsHeld(): bool
    {
        return $this->state !== 'live';
    }
}
