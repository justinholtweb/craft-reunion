<?php

declare(strict_types=1);

namespace justinholtweb\reunion\models;

use craft\base\Model;
use craft\helpers\App;

/**
 * Reunion's settings.
 *
 * Nothing is `required`: a required setting stops a fresh install saving *any* setting until it is
 * filled in. Values are validated for sense when present.
 */
class Settings extends Model
{
    public const MODERATION_NONE = 'none';
    public const MODERATION_FIRST = 'first';
    public const MODERATION_ALL = 'all';

    /** The front-end base path. Empty switches the shipped front end off (the Twig API still works). */
    public string $forumPath = 'forums';

    public int $topicsPerPage = 25;
    public int $postsPerPage = 20;

    // Content
    // -------------------------------------------------------------------------

    public bool $allowImages = false;
    public int $maxPostLength = 20000;
    public int $maxTitleLength = 150;

    /** Minutes an author may edit their own post. 0 = always. */
    public int $editWindowMinutes = 60;

    /** Whether authors may delete their own replies (within the edit window). */
    public bool $allowAuthorDelete = true;

    // Moderation and spam
    // -------------------------------------------------------------------------

    /** none, first (a member's first post is held), or all. */
    public string $moderationMode = self::MODERATION_NONE;

    public int $minSecondsBetweenPosts = 15;
    public int $maxTopicsPerHour = 5;
    public int $maxPostsPerHour = 60;

    /** A member with fewer live posts than this counts as new for the link cap. */
    public int $newMemberPostThreshold = 3;

    /** How many links a new member's post may carry before it is held. */
    public int $newMemberLinkLimit = 1;

    /** One per line. Matched as whole words, case-insensitively. */
    public string $blockedWords = '';

    /** hold or spam. */
    public string $blockedWordsAction = 'hold';

    public string $honeypotField = 'reunionWebsite';
    public int $minSubmitSeconds = 3;

    /** Akismet API key, or an environment variable naming one. */
    public string $akismetKey = '';

    // Notifications
    // -------------------------------------------------------------------------

    public bool $notificationsEnabled = true;
    public bool $autoSubscribeOwnTopics = true;
    public bool $autoSubscribeOnReply = false;
    public bool $notifyModeratorsOfHeld = true;
    public bool $notifyMentions = true;

    /** Send from a queue job (recommended) rather than inline. */
    public bool $queueNotifications = true;

    /** After this many days a topic counts as read whatever the read table says. */
    public int $unreadDays = 90;

    // Pro
    // -------------------------------------------------------------------------

    /** @var string Comma-separated reaction keys; each maps to an emoji in {@see self::REACTION_EMOJI}. */
    public string $reactions = 'like,love,laugh,thanks,wow';

    /** Open reports at which a post is hidden pending review. 0 = never automatically. */
    public int $reportThreshold = 3;

    public bool $trustEnabled = true;
    public int $trust1Posts = 3;
    public int $trust1Days = 1;
    public int $trust2Posts = 20;
    public int $trust2Days = 14;
    public int $trust3Posts = 100;
    public int $trust3Days = 60;

    public ?string $attachmentVolumeUid = null;
    public string $attachmentExtensions = 'jpg,jpeg,png,gif,webp,pdf,txt,zip';
    public int $attachmentMaxKb = 4096;
    public int $attachmentMaxFiles = 4;

    /** The weekday weekly digests go out on, 1 (Monday) to 7. */
    public int $digestWeekday = 1;

    public const REACTION_EMOJI = [
        'like' => '👍',
        'love' => '❤️',
        'laugh' => '😂',
        'thanks' => '🙏',
        'wow' => '😮',
        'celebrate' => '🎉',
        'sad' => '😢',
        'insightful' => '💡',
    ];

    protected function defineRules(): array
    {
        return [
            [['topicsPerPage', 'postsPerPage'], 'integer', 'min' => 5, 'max' => 100],
            [['maxPostLength'], 'integer', 'min' => 100, 'max' => 200000],
            [['maxTitleLength'], 'integer', 'min' => 20, 'max' => 255],
            [['editWindowMinutes', 'minSecondsBetweenPosts', 'maxTopicsPerHour', 'maxPostsPerHour',
                'newMemberPostThreshold', 'newMemberLinkLimit', 'minSubmitSeconds', 'reportThreshold',
                'trust1Posts', 'trust1Days', 'trust2Posts', 'trust2Days', 'trust3Posts', 'trust3Days',
                'attachmentMaxKb', 'attachmentMaxFiles', ], 'integer', 'min' => 0],
            [['unreadDays'], 'integer', 'min' => 1, 'max' => 3650],
            [['digestWeekday'], 'integer', 'min' => 1, 'max' => 7],
            [['moderationMode'], 'in', 'range' => [self::MODERATION_NONE, self::MODERATION_FIRST, self::MODERATION_ALL]],
            [['blockedWordsAction'], 'in', 'range' => ['hold', 'spam']],
            [['forumPath'], 'match', 'pattern' => '/^[a-z0-9\-_\/]*$/i'],
            [['honeypotField'], 'match', 'pattern' => '/^[A-Za-z][A-Za-z0-9_]{2,40}$/'],
            [['honeypotField'], 'in', 'range' => ['token', 'p', 'action', 'title', 'body', 'source', 'forum', 'topicId', 'postId', 'CRAFT_CSRF_TOKEN'], 'not' => true],
        ];
    }

    public function getForumPath(): string
    {
        return trim($this->forumPath, '/');
    }

    public function getAkismetKey(): string
    {
        return trim((string)App::parseEnv($this->akismetKey));
    }

    /** @return string[] */
    public function getBlockedWords(): array
    {
        $words = preg_split('/\R/', $this->blockedWords) ?: [];

        return array_values(array_filter(array_map(static fn($w) => mb_strtolower(trim((string)$w)), $words), static fn($w) => $w !== ''));
    }

    /** @return array<string, string> key => emoji, only for keys the site enabled. */
    public function getReactionSet(): array
    {
        $set = [];

        foreach (explode(',', $this->reactions) as $key) {
            $key = trim($key);

            if (isset(self::REACTION_EMOJI[$key])) {
                $set[$key] = self::REACTION_EMOJI[$key];
            }
        }

        return $set;
    }

    /** @return string[] */
    public function getAttachmentExtensions(): array
    {
        return array_values(array_filter(array_map(
            static fn($e) => strtolower(trim(ltrim((string)$e, '.'))),
            explode(',', $this->attachmentExtensions),
        ), static fn($e) => $e !== '' && !in_array($e, ['php', 'phtml', 'phar', 'html', 'htm', 'svg', 'js', 'exe', 'sh'], true)));
    }
}
