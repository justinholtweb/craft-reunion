<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Models;

/**
 * What each edition allows, in one place.
 *
 * **Lite is a complete forum.** Forums, sub-forums, topics, replies, stickies, closing, moving,
 * favourites, subscriptions, mentions, unread tracking, profiles, per-forum moderators, approval
 * queues, bans and the whole spam pipeline (Akismet included) are Lite, with no caps on anything
 * that grows with the community. bbPress core parity is Lite.
 *
 * Pro is what a community needs once one moderator can't read everything, or once the forum is
 * part of a product: private group forums, crowd reports, trust levels, reactions, accepted
 * answers, polls, attachments, digests, merge/split and analytics.
 *
 * **Downgrades never delete.** Restricted forums fail closed; reactions, polls, attachments and
 * accepted answers keep displaying but can't be added to; digest members get immediate email.
 */
final class Edition
{
    public static function allowsRestrictedForums(bool $isPro): bool
    {
        return $isPro;
    }

    public static function allowsReports(bool $isPro): bool
    {
        return $isPro;
    }

    public static function allowsTrustLevels(bool $isPro): bool
    {
        return $isPro;
    }

    public static function allowsReactions(bool $isPro): bool
    {
        return $isPro;
    }

    public static function allowsSolved(bool $isPro): bool
    {
        return $isPro;
    }

    public static function allowsPolls(bool $isPro): bool
    {
        return $isPro;
    }

    public static function allowsAttachments(bool $isPro): bool
    {
        return $isPro;
    }

    public static function allowsDigests(bool $isPro): bool
    {
        return $isPro;
    }

    public static function allowsMergeSplit(bool $isPro): bool
    {
        return $isPro;
    }

    public static function allowsAnalytics(bool $isPro): bool
    {
        return $isPro;
    }

    /** @return array<string, string> feature => label, for the "what Pro adds" panel. */
    public static function proFeatures(): array
    {
        return [
            'restrictedForums' => 'Group-restricted forums',
            'reports' => 'Reports and the moderation queue',
            'trustLevels' => 'Trust levels',
            'reactions' => 'Reactions',
            'solved' => 'Accepted answers',
            'polls' => 'Polls',
            'attachments' => 'Attachments',
            'digests' => 'Subscription digests',
            'mergeSplit' => 'Merge and split topics',
            'analytics' => 'Analytics',
        ];
    }
}
