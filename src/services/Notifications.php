<?php

declare(strict_types=1);

namespace justinholtweb\reunion\services;

use Craft;
use craft\base\Component;
use craft\elements\User;
use craft\helpers\Queue;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\helpers\Markdown as MarkdownHelper;
use justinholtweb\reunion\jobs\SendNotifications;
use justinholtweb\reunion\Plugin;
use Throwable;

/**
 * Email, through Craft's mailer and Craft's own System Messages.
 *
 * The wording of every message lives in Settings → Email → System Messages, where a site edits it
 * like Craft's own. Messages are given **plain strings** only (titles, names, an excerpt, URLs),
 * never elements: the sandbox Craft renders them in refuses native element attributes, and a
 * member's text has no business being evaluated as a template anyway.
 *
 * Recipients are worked out at send time, in a queue job: subscribers to the topic or any forum
 * above it, plus anyone mentioned, minus the author, minus anyone banned, minus anyone who can no
 * longer read the post *now*. Digest members (Pro) are skipped here and caught by the digest.
 */
class Notifications extends Component
{
    public const MESSAGE_NEW_TOPIC = 'reunion_new_topic';
    public const MESSAGE_NEW_REPLY = 'reunion_new_reply';
    public const MESSAGE_MENTION = 'reunion_mention';
    public const MESSAGE_HELD = 'reunion_held_for_review';
    public const MESSAGE_DIGEST = 'reunion_digest';

    /** @return array<int, array<string, string>> */
    public static function systemMessages(): array
    {
        return [
            [
                'key' => self::MESSAGE_NEW_TOPIC,
                'heading' => Craft::t('reunion', 'When a topic is started in a forum somebody follows'),
                'subject' => 'New topic in {{ forumNamePlain }}: {{ topicTitlePlain }}',
                'body' => "Hi {{ recipientName }},\n\n{{ authorName }} started a new topic in {{ forumName }}:\n\n**{{ topicTitle }}**\n\n> {{ excerpt }}\n\n[Read it]({{ url }})\n\n---\n\n[Stop following {{ forumName }}]({{ unsubscribeUrl }})",
            ],
            [
                'key' => self::MESSAGE_NEW_REPLY,
                'heading' => Craft::t('reunion', 'When somebody replies to a topic somebody follows'),
                'subject' => 'Re: {{ topicTitlePlain }}',
                'body' => "Hi {{ recipientName }},\n\n{{ authorName }} replied to **{{ topicTitle }}**:\n\n> {{ excerpt }}\n\n[Read the reply]({{ url }})\n\n---\n\n[Stop following this topic]({{ unsubscribeUrl }})",
            ],
            [
                'key' => self::MESSAGE_MENTION,
                'heading' => Craft::t('reunion', 'When a member is mentioned in a post'),
                'subject' => '{{ authorNamePlain }} mentioned you in “{{ topicTitlePlain }}”',
                'body' => "Hi {{ recipientName }},\n\n{{ authorName }} mentioned you in **{{ topicTitle }}**:\n\n> {{ excerpt }}\n\n[See the post]({{ url }})",
            ],
            [
                'key' => self::MESSAGE_HELD,
                'heading' => Craft::t('reunion', 'When a post is held for review (to moderators)'),
                'subject' => 'Waiting for review: {{ topicTitlePlain }}',
                'body' => "Hi {{ recipientName }},\n\nA post by {{ authorName }} in {{ forumName }} is waiting for review:\n\n**{{ topicTitle }}**\n\n> {{ excerpt }}\n\n[Review it]({{ url }})",
            ],
            [
                'key' => self::MESSAGE_DIGEST,
                'heading' => Craft::t('reunion', 'The daily or weekly digest (Pro)'),
                'subject' => 'What’s new in the forums',
                'body' => "Hi {{ recipientName }},\n\nHere’s what happened in the topics and forums you follow:\n\n{{ summary }}\n\n---\n\n[Change how often you hear from us]({{ preferencesUrl }})",
            ],
        ];
    }

    public function queueForPost(Post $post, bool $isNewTopic): void
    {
        if (!Plugin::getInstance()->getSettings()->notificationsEnabled) {
            return;
        }

        if (Plugin::getInstance()->getSettings()->queueNotifications) {
            Queue::push(new SendNotifications(['postId' => (int)$post->id, 'isNewTopic' => $isNewTopic]));

            return;
        }

        try {
            $this->sendForPost((int)$post->id, $isNewTopic);
        } catch (Throwable $e) {
            Craft::warning('Reunion could not send notifications for post ' . $post->id . ': ' . $e->getMessage(), Plugin::LOG_CATEGORY);
        }
    }

    /**
     * Work out who hears about this post and tell them.
     *
     * @return array<string, int[]> message key => user IDs it was sent to (for tests and logs)
     */
    public function sendForPost(int $postId, bool $isNewTopic): array
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $sent = [];

        $post = Post::find()->id($postId)->status(null)->one();
        $topic = $post?->getTopic();
        $forum = $topic?->getForum();

        if ($post === null || $topic === null || $forum === null) {
            return $sent;
        }

        $author = $post->getAuthor();

        // Held content goes to the moderators, and nowhere else until it is approved.
        $held = !$topic->getIsLive() || !$post->getIsLive();

        if ($held) {
            if ($settings->notifyModeratorsOfHeld && $topic->state !== Topic::STATE_SPAM && $post->state !== Post::STATE_SPAM) {
                foreach ($this->moderatorsOf($topic) as $moderator) {
                    if ($moderator->id !== $author?->id && $this->send(self::MESSAGE_HELD, $moderator, $post, $topic, null)) {
                        $sent[self::MESSAGE_HELD][] = (int)$moderator->id;
                    }
                }
            }

            return $sent;
        }

        $done = [(int)($author?->id ?? 0) => true];

        if ($settings->notifyMentions) {
            foreach ($plugin->content->mentionedUsers((string)$post->source) as $user) {
                if (!isset($done[(int)$user->id]) && $this->mayReceive($user, $post)) {
                    $done[(int)$user->id] = true;

                    if ($this->send(self::MESSAGE_MENTION, $user, $post, $topic, null)) {
                        $sent[self::MESSAGE_MENTION][] = (int)$user->id;
                    }
                }
            }
        }

        $key = $isNewTopic ? self::MESSAGE_NEW_TOPIC : self::MESSAGE_NEW_REPLY;
        $target = $isNewTopic ? 'f' . $forum->id : 't' . $topic->id;
        $ids = array_values(array_filter($plugin->subscriptions->subscriberIds($topic), static fn(int $id) => !isset($done[$id])));

        foreach (array_chunk($ids, 200) as $chunk) {
            foreach (User::find()->id($chunk)->status(User::STATUS_ACTIVE)->all() as $user) {
                if ($plugin->members->digestFor((int)$user->id) !== null) {
                    continue;
                }

                if ($this->mayReceive($user, $post) && $this->send($key, $user, $post, $topic, $target)) {
                    $sent[$key][] = (int)$user->id;
                }
            }
        }

        return $sent;
    }

    private function mayReceive(User $user, Post $post): bool
    {
        $plugin = Plugin::getInstance();

        return !$plugin->members->isBanned($user) && $plugin->access->canViewPost($post, $user);
    }

    /** @return User[] */
    public function moderatorsOf(Topic $topic): array
    {
        $forum = $topic->getForum();

        if ($forum === null) {
            return [];
        }

        $users = [];
        $permissions = [Access::PERMISSION_MODERATE_ALL];

        foreach (array_merge([$forum], $forum->getAncestors()) as $level) {
            $permissions[] = Access::moderatePermission($level);
        }

        foreach ($permissions as $permission) {
            foreach (User::find()->can($permission)->status(User::STATUS_ACTIVE)->limit(50)->all() as $user) {
                $users[(int)$user->id] = $user;
            }
        }

        foreach (User::find()->admin(true)->status(User::STATUS_ACTIVE)->limit(20)->all() as $user) {
            $users[(int)$user->id] = $user;
        }

        return array_values($users);
    }

    /**
     * @param string|null $target `t<id>` or `f<id>` for the unsubscribe link
     */
    private function send(string $key, User $to, Post $post, Topic $topic, ?string $target): bool
    {
        $plugin = Plugin::getInstance();
        $forum = $topic->getForum();
        $url = $key === self::MESSAGE_HELD ? (string)$post->getCpEditUrl() : (string)$post->getUrl();

        // Everything a member controls is Markdown-escaped for the body, which Craft renders as
        // Markdown. Subjects are not rendered, so they get the `…Plain` copies.
        $md = static fn(string $text) => MarkdownHelper::escape($text);
        $title = (string)$topic->title;
        $forumName = (string)$forum?->name;
        $authorName = $post->getAuthorName();

        $variables = [
            'recipientName' => $md((string)($to->getFriendlyName() ?? $to->username)),
            'authorName' => $md($authorName),
            'authorNamePlain' => $authorName,
            'topicTitle' => $md($title),
            'topicTitlePlain' => $title,
            'forumName' => $md($forumName),
            'forumNamePlain' => $forumName,
            'excerpt' => $md($plugin->content->excerpt((string)$post->bodyHtml, 300)),
            'url' => $url,
            'unsubscribeUrl' => $target !== null ? (string)$plugin->subscriptions->unsubscribeUrl((int)$to->id, $target) : '',
        ];

        try {
            return Craft::$app->getMailer()->composeFromKey($key, $variables)->setTo($to)->send();
        } catch (Throwable $e) {
            Craft::warning(sprintf('Reunion could not email user %d (%s): %s', $to->id, $key, $e->getMessage()), Plugin::LOG_CATEGORY);

            return false;
        }
    }
}
