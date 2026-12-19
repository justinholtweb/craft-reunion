<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Services;

use Closure;
use CraftCms\Cms\Email\Data\EmailSettings;
use CraftCms\Cms\SystemMessage\Models\SystemMessage;
use CraftCms\Cms\SystemMessage\SystemMessages;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Testing\Fakes\MailFake;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Jobs\SendNotifications;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Support\Markdown;
use Throwable;

use function CraftCms\Cms\t;

/**
 * Email, through Craft's mailer and Craft's own System Messages.
 *
 * The wording of every message lives in Settings → Email → System Messages, where a site edits it
 * like Craft's own. Messages are given **plain strings** only (titles, names, an excerpt, URLs),
 * never elements: the sandbox Craft renders them in refuses native element attributes, and a
 * member's text has no business being evaluated as a template anyway. (Craft 6 adds the recipient
 * as `user` itself; the messages don't use it.)
 *
 * Recipients are worked out at send time, in a queue job: subscribers to the topic or any forum
 * above it, plus anyone mentioned, minus the author, minus anyone banned, minus anyone who can no
 * longer read the post *now*. Digest members (Pro) are skipped here and caught by the digest.
 *
 * Each recipient gets a fresh mailable: Laravel's `to()` appends, so a reused one would send the
 * second message to both.
 */
class Notifications
{
    public const string MESSAGE_NEW_TOPIC = 'reunion_new_topic';

    public const string MESSAGE_NEW_REPLY = 'reunion_new_reply';

    public const string MESSAGE_MENTION = 'reunion_mention';

    public const string MESSAGE_HELD = 'reunion_held_for_review';

    public const string MESSAGE_DIGEST = 'reunion_digest';

    /**
     * Reunion's system messages, for `Reunion::getSystemMessages()`: key => a factory Craft calls
     * when it first needs the defaults (so the headings are translated in the request's locale).
     *
     * @return array<string, Closure(): SystemMessage>
     */
    public static function systemMessages(): array
    {
        $post = static fn (): array => [
            'recipientName' => t('Recipient’s name', category: 'reunion'),
            'authorName' => t('Author’s name (Markdown-escaped)', category: 'reunion'),
            'authorNamePlain' => t('Author’s name (plain, for the subject)', category: 'reunion'),
            'topicTitle' => t('Topic title (Markdown-escaped)', category: 'reunion'),
            'topicTitlePlain' => t('Topic title (plain, for the subject)', category: 'reunion'),
            'forumName' => t('Forum name (Markdown-escaped)', category: 'reunion'),
            'forumNamePlain' => t('Forum name (plain, for the subject)', category: 'reunion'),
            'excerpt' => t('The start of the post (Markdown-escaped)', category: 'reunion'),
            'url' => t('Link to the post', category: 'reunion'),
            'unsubscribeUrl' => t('Signed unsubscribe link', category: 'reunion'),
        ];

        $message = static fn (string $key, string $heading, string $subject, string $body, Closure $variables): Closure => static fn (): SystemMessage => new SystemMessage([
            'key' => $key,
            'heading' => $heading,
            'subject' => $subject,
            'body' => $body,
            'variables' => $variables(),
        ]);

        return [
            self::MESSAGE_NEW_TOPIC => $message(
                self::MESSAGE_NEW_TOPIC,
                t('When a topic is started in a forum somebody follows', category: 'reunion'),
                'New topic in {{ forumNamePlain }}: {{ topicTitlePlain }}',
                "Hi {{ recipientName }},\n\n{{ authorName }} started a new topic in {{ forumName }}:\n\n**{{ topicTitle }}**\n\n> {{ excerpt }}\n\n[Read it]({{ url }})\n\n---\n\n[Stop following {{ forumName }}]({{ unsubscribeUrl }})",
                $post,
            ),
            self::MESSAGE_NEW_REPLY => $message(
                self::MESSAGE_NEW_REPLY,
                t('When somebody replies to a topic somebody follows', category: 'reunion'),
                'Re: {{ topicTitlePlain }}',
                "Hi {{ recipientName }},\n\n{{ authorName }} replied to **{{ topicTitle }}**:\n\n> {{ excerpt }}\n\n[Read the reply]({{ url }})\n\n---\n\n[Stop following this topic]({{ unsubscribeUrl }})",
                $post,
            ),
            self::MESSAGE_MENTION => $message(
                self::MESSAGE_MENTION,
                t('When a member is mentioned in a post', category: 'reunion'),
                '{{ authorNamePlain }} mentioned you in “{{ topicTitlePlain }}”',
                "Hi {{ recipientName }},\n\n{{ authorName }} mentioned you in **{{ topicTitle }}**:\n\n> {{ excerpt }}\n\n[See the post]({{ url }})",
                $post,
            ),
            self::MESSAGE_HELD => $message(
                self::MESSAGE_HELD,
                t('When a post is held for review (to moderators)', category: 'reunion'),
                'Waiting for review: {{ topicTitlePlain }}',
                "Hi {{ recipientName }},\n\nA post by {{ authorName }} in {{ forumName }} is waiting for review:\n\n**{{ topicTitle }}**\n\n> {{ excerpt }}\n\n[Review it]({{ url }})",
                $post,
            ),
            self::MESSAGE_DIGEST => $message(
                self::MESSAGE_DIGEST,
                t('The daily or weekly digest (Pro)', category: 'reunion'),
                'What’s new in the forums',
                "Hi {{ recipientName }},\n\nHere’s what happened in the topics and forums you follow:\n\n{{ summary }}\n\n---\n\n[Change how often you hear from us]({{ preferencesUrl }})",
                static fn (): array => [
                    'recipientName' => t('Recipient’s name', category: 'reunion'),
                    'summary' => t('The new posts, as a Markdown list', category: 'reunion'),
                    'preferencesUrl' => t('Link to the member’s forum profile', category: 'reunion'),
                ],
            ),
        ];
    }

    public function queueForPost(Post $post, bool $isNewTopic): void
    {
        $settings = Reunion::getInstance()->getSettings();

        if (! $settings->notificationsEnabled) {
            return;
        }

        if ($settings->queueNotifications) {
            // After commit: a moderator's approval may still be inside its transaction, and a
            // worker that ran first would find the post still held.
            SendNotifications::dispatch((int) $post->id, $isNewTopic)->afterCommit();

            return;
        }

        try {
            $this->sendForPost((int) $post->id, $isNewTopic);
        } catch (Throwable $e) {
            Log::warning('Reunion could not send notifications for post '.$post->id.': '.$e->getMessage());
        }
    }

    /**
     * Work out who hears about this post and tell them.
     *
     * @return array<string, list<int>> message key => user IDs it was sent to (for tests and logs)
     */
    public function sendForPost(int $postId, bool $isNewTopic): array
    {
        $plugin = Reunion::getInstance();
        $settings = $plugin->getSettings();
        $sent = [];

        $post = Post::find()->id($postId)->status(null)->one();
        $post = $post instanceof Post ? $post : null;
        $topic = $post?->getTopic();
        $forum = $topic?->getForum();

        if ($post === null || $topic === null || $forum === null) {
            return $sent;
        }

        $author = $post->getAuthor();

        // Held content goes to the moderators, and nowhere else until it is approved.
        $held = ! $topic->getIsLive() || ! $post->getIsLive();

        if ($held) {
            if ($settings->notifyModeratorsOfHeld && $topic->state !== Topic::STATE_SPAM && $post->state !== Post::STATE_SPAM) {
                foreach ($this->moderatorsOf($topic) as $moderator) {
                    if ($moderator->id !== $author?->id && $this->send(self::MESSAGE_HELD, $moderator, $post, $topic, null)) {
                        $sent[self::MESSAGE_HELD][] = (int) $moderator->id;
                    }
                }
            }

            return $sent;
        }

        $done = [(int) ($author->id ?? 0) => true];

        if ($settings->notifyMentions) {
            foreach ($plugin->content->mentionedUsers((string) $post->source) as $user) {
                if (! isset($done[(int) $user->id]) && $this->mayReceive($user, $post)) {
                    $done[(int) $user->id] = true;

                    if ($this->send(self::MESSAGE_MENTION, $user, $post, $topic, null)) {
                        $sent[self::MESSAGE_MENTION][] = (int) $user->id;
                    }
                }
            }
        }

        $key = $isNewTopic ? self::MESSAGE_NEW_TOPIC : self::MESSAGE_NEW_REPLY;
        $target = $isNewTopic ? 'f'.$forum->id : 't'.$topic->id;
        $ids = array_values(array_filter($plugin->subscriptions->subscriberIds($topic), static fn (int $id) => ! isset($done[$id])));

        foreach (array_chunk($ids, 200) as $chunk) {
            foreach (User::find()->id($chunk)->status(User::STATUS_ACTIVE)->all() as $user) {
                if (! $user instanceof User || $plugin->members->digestFor((int) $user->id) !== null) {
                    continue;
                }

                if ($this->mayReceive($user, $post) && $this->send($key, $user, $post, $topic, $target)) {
                    $sent[$key][] = (int) $user->id;
                }
            }
        }

        return $sent;
    }

    private function mayReceive(User $user, Post $post): bool
    {
        $plugin = Reunion::getInstance();

        return ! $plugin->members->isBanned($user) && $plugin->access->canViewPost($post, $user);
    }

    /** @return list<User> */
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
                if ($user instanceof User) {
                    $users[(int) $user->id] = $user;
                }
            }
        }

        foreach (User::find()->admin()->status(User::STATUS_ACTIVE)->limit(20)->all() as $user) {
            if ($user instanceof User) {
                $users[(int) $user->id] = $user;
            }
        }

        return array_values($users);
    }

    /**
     * @param  string|null  $target  `t<id>` or `f<id>` for the unsubscribe link
     */
    private function send(string $key, User $to, Post $post, Topic $topic, ?string $target): bool
    {
        $plugin = Reunion::getInstance();
        $forum = $topic->getForum();
        $url = $key === self::MESSAGE_HELD ? (string) $post->getCpEditUrl() : (string) $post->getUrl();

        // Everything a member controls is Markdown-escaped for the body, which Craft renders as
        // Markdown. Subjects are not rendered, so they get the `…Plain` copies.
        $md = static fn (string $text): string => Markdown::escape($text);
        $title = (string) $topic->title;
        $forumName = (string) $forum?->name;
        $authorName = $post->getAuthorName();

        return $this->sendMessage($key, $to, [
            'recipientName' => $md((string) ($to->getFriendlyName() ?? $to->username)),
            'authorName' => $md($authorName),
            'authorNamePlain' => $authorName,
            'topicTitle' => $md($title),
            'topicTitlePlain' => $title,
            'forumName' => $md($forumName),
            'forumNamePlain' => $forumName,
            'excerpt' => $md($plugin->content->excerpt((string) $post->bodyHtml, 300)),
            'url' => $url,
            'unsubscribeUrl' => $target !== null ? (string) $plugin->subscriptions->unsubscribeUrl((int) $to->id, $target) : '',
        ]);
    }

    /**
     * Send one of Reunion's system messages to one member, the way Craft sends its own: a fresh
     * `SystemMessageMailable` (the member's language, their affiliated site's email settings) on
     * the mailer Settings → Email names. Failures are logged, not thrown.
     *
     * @param  array<string, mixed>  $variables
     */
    public function sendMessage(string $key, User $to, array $variables): bool
    {
        if ((string) $to->email === '') {
            return false;
        }

        try {
            $mailable = app(SystemMessages::class)->mailable($key, $to, $variables);
            $mailer = EmailSettings::fromProjectConfig()->resolveForSite($mailable->siteId)->mailer;

            $sent = Mail::mailer($mailer)->sendNow($mailable);

            // Null means a `MessageSending` listener vetoed it — or that `Mail::fake()` recorded
            // it, which counts as sent.
            return $sent !== null || Mail::getFacadeRoot() instanceof MailFake;
        } catch (Throwable $e) {
            Log::warning(sprintf('Reunion could not email user %d (%s): %s', $to->id, $key, $e->getMessage()));

            return false;
        }
    }
}
