<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Events;

use CraftCms\Cms\User\Elements\User;
use JustinHoltWeb\Reunion\Models\Forum;

/**
 * Dispatched after Reunion's own spam checks, so another plugin or module can return a verdict.
 * Replaces Reunion 5's `Spam::EVENT_CHECK_SPAM` / `CheckSpamEvent`.
 *
 * ```php
 * Event::listen(CheckingSpam::class, function (CheckingSpam $event) {
 *     if (str_contains($event->source, 'casino')) {
 *         $event->state = 'spam';
 *         $event->reason = 'casino';
 *     }
 * });
 * ```
 *
 * Set `$state` to `pending` (hold for review) or `spam`; leave it `live` to allow. A listener can
 * only make the verdict stricter — Reunion ignores an attempt to turn its own `spam` into `live`.
 */
final class CheckingSpam
{
    public function __construct(
        public readonly User $user,
        public readonly Forum $forum,
        public readonly string $title,
        public readonly string $source,
        /** `topic` or `reply` */
        public readonly string $kind,
        public string $state = 'live',
        public ?string $reason = null,
    ) {}
}
