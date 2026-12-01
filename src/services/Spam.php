<?php

declare(strict_types=1);

namespace justinholtweb\reunion\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\Template;
use DateTime;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\events\CheckSpamEvent;
use justinholtweb\reunion\models\Forum;
use justinholtweb\reunion\models\Settings;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\records\Table;
use Throwable;
use Twig\Markup;

/**
 * The front door, in cost order.
 *
 * **Refusals** ({@see refusal()}) stop the request: a filled honeypot, a form submitted faster
 * than a person can type, and the throttles. Bots get one generic message; the throttles say what
 * they are, because they are the one refusal a real member needs to understand.
 *
 * **Verdicts** ({@see verdict()}) decide what happens to content that was let in: published,
 * held for review (`pending`), or filed as `spam`. A spammer is told their post was submitted for
 * review, which is true and tells them nothing.
 *
 * Akismet fails *open* on network errors. A forum must not stop working because Akismet is down.
 */
class Spam extends Component
{
    public const EVENT_CHECK_SPAM = 'checkSpam';

    public const KIND_TOPIC = 'topic';
    public const KIND_REPLY = 'reply';

    public const STAMP_FIELD = 'reunionStamp';

    /**
     * Whether to refuse this submission outright, and the message to show if so.
     *
     * @param array<string, mixed> $posted
     */
    public function refusal(array $posted, User $user, string $kind): ?string
    {
        $settings = Plugin::getInstance()->getSettings();

        if (trim((string)($posted[$settings->honeypotField] ?? '')) !== '' || !$this->checkStamp($posted, $settings)) {
            Craft::info(sprintf('Reunion refused a %s from user %d (bot check).', $kind, $user->id), Plugin::LOG_CATEGORY);

            return Craft::t('reunion', 'We couldn’t post that. Please try again in a moment.');
        }

        if ($user->admin || Plugin::getInstance()->access->isModerator($user)) {
            return null;
        }

        return $this->throttle($user, $kind, $settings);
    }

    /** @param array<string, mixed> $posted */
    private function checkStamp(array $posted, Settings $settings): bool
    {
        if ($settings->minSubmitSeconds <= 0) {
            return true;
        }

        $rendered = Craft::$app->getSecurity()->validateData((string)($posted[self::STAMP_FIELD] ?? ''));

        return $rendered !== false && (time() - (int)$rendered) >= $settings->minSubmitSeconds;
    }

    public function stamp(): string
    {
        return Craft::$app->getSecurity()->hashData((string)time());
    }

    /**
     * The hidden fields every posting form carries: the signed stamp and the honeypot.
     */
    public function formFields(): Markup
    {
        $settings = Plugin::getInstance()->getSettings();

        return Template::raw(
            Html::hiddenInput(self::STAMP_FIELD, $this->stamp())
            . Html::tag('div', Html::label(Craft::t('reunion', 'Leave this empty'), 'reunion-hp-' . $settings->honeypotField)
                . Html::textInput($settings->honeypotField, '', ['id' => 'reunion-hp-' . $settings->honeypotField, 'autocomplete' => 'off', 'tabindex' => '-1']),
                ['class' => 'reunion-hp', 'aria-hidden' => 'true', 'style' => 'position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden']),
        );
    }

    /** bbPress's "seconds between posts", plus hourly caps — counted from the posts themselves. */
    private function throttle(User $user, string $kind, Settings $settings): ?string
    {
        $last = (new Query())->from(Table::POSTS)->where(['authorId' => $user->id])->max('postedAt');

        if ($settings->minSecondsBetweenPosts > 0 && $last !== null) {
            $elapsed = time() - (new DateTime($last . ' UTC'))->getTimestamp();

            if ($elapsed < $settings->minSecondsBetweenPosts) {
                return Craft::t('reunion', 'You’re posting too quickly. Please wait {seconds} seconds and try again.', [
                    'seconds' => $settings->minSecondsBetweenPosts - $elapsed,
                ]);
            }
        }

        $since = Db::prepareDateForDb((new DateTime())->modify('-1 hour'));

        if ($kind === self::KIND_TOPIC && $settings->maxTopicsPerHour > 0) {
            $topics = (int)(new Query())->from(Table::TOPICS)->where(['authorId' => $user->id])->andWhere(['>=', 'postedAt', $since])->count();

            if ($topics >= $settings->maxTopicsPerHour) {
                return Craft::t('reunion', 'You’ve started a lot of topics in the last hour. Please try again later.');
            }
        }

        if ($settings->maxPostsPerHour > 0) {
            $posts = (int)(new Query())->from(Table::POSTS)->where(['authorId' => $user->id])->andWhere(['>=', 'postedAt', $since])->count();

            if ($posts >= $settings->maxPostsPerHour) {
                return Craft::t('reunion', 'You’ve posted a lot in the last hour. Please try again later.');
            }
        }

        return null;
    }

    /**
     * What to do with content that was let in: `live`, `pending` or `spam`, and why.
     *
     * @return array{0: string, 1: ?string}
     */
    public function verdict(User $user, Forum $forum, string $title, string $source, string $kind): array
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();

        if ($user->admin || $plugin->access->canModerate($forum, $user)) {
            return [Post::STATE_LIVE, null];
        }

        $state = Post::STATE_LIVE;
        $reason = null;

        // Duplicate: the same body from the same member in the last ten minutes.
        $recent = (new Query())->select(['source'])->from(Table::POSTS)
            ->where(['authorId' => $user->id])
            ->andWhere(['>=', 'postedAt', Db::prepareDateForDb((new DateTime())->modify('-10 minutes'))])
            ->column();

        foreach ($recent as $previous) {
            if (trim((string)$previous) === trim($source)) {
                return [Post::STATE_SPAM, 'duplicate'];
            }
        }

        // Blocked words, matched as whole words.
        $haystack = mb_strtolower($title . "\n" . $source);

        foreach ($settings->getBlockedWords() as $word) {
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])/u', $haystack)) {
                $hit = $settings->blockedWordsAction === 'spam' ? Post::STATE_SPAM : Post::STATE_PENDING;

                if ($hit === Post::STATE_SPAM) {
                    return [Post::STATE_SPAM, 'blockedWord'];
                }

                [$state, $reason] = [Post::STATE_PENDING, 'blockedWord'];
            }
        }

        // New members and links.
        if ($state === Post::STATE_LIVE && $plugin->members->isNew($user)
            && $plugin->content->countLinks($source) > $settings->newMemberLinkLimit) {
            [$state, $reason] = [Post::STATE_PENDING, 'links'];
        }

        // Approval modes.
        if ($state === Post::STATE_LIVE) {
            $trust = $plugin->members->trustLevel($user);

            if ($settings->moderationMode === Settings::MODERATION_ALL) {
                [$state, $reason] = [Post::STATE_PENDING, 'moderationAll'];
            } elseif ($settings->moderationMode === Settings::MODERATION_FIRST && $trust < 2 && !$this->hasApprovedPost($user)) {
                [$state, $reason] = [Post::STATE_PENDING, 'firstPost'];
            } elseif ($trust === 0 && $this->trustGates()) {
                [$state, $reason] = [Post::STATE_PENDING, 'trust0'];
            }
        }

        // Akismet.
        if ($state !== Post::STATE_SPAM && $settings->getAkismetKey() !== '' && $this->akismetSaysSpam($user, $title . "\n\n" . $source, $kind)) {
            [$state, $reason] = [Post::STATE_SPAM, 'akismet'];
        }

        if ($this->hasEventHandlers(self::EVENT_CHECK_SPAM)) {
            $event = new CheckSpamEvent([
                'user' => $user,
                'forum' => $forum,
                'title' => $title,
                'source' => $source,
                'kind' => $kind,
                'state' => $state,
                'reason' => $reason,
            ]);
            $this->trigger(self::EVENT_CHECK_SPAM, $event);

            // A handler can only tighten the verdict.
            $rank = [Post::STATE_LIVE => 0, Post::STATE_PENDING => 1, Post::STATE_SPAM => 2];

            if (isset($rank[$event->state]) && $rank[$event->state] > $rank[$state]) {
                [$state, $reason] = [$event->state, $event->reason ?? 'event'];
            }
        }

        return [$state, $reason];
    }

    /** Trust level 0 is held only on Pro with trust levels on; Lite has no level 0. */
    private function trustGates(): bool
    {
        $plugin = Plugin::getInstance();

        return $plugin->isPro() && $plugin->getSettings()->trustEnabled;
    }

    /** Whether the member already has a live post — "first post" moderation lets them through after one. */
    private function hasApprovedPost(User $user): bool
    {
        return (new Query())->from(Table::POSTS)->where(['authorId' => $user->id, 'state' => Post::STATE_LIVE])->exists();
    }

    private function akismetSaysSpam(User $user, string $content, string $kind): bool
    {
        $key = Plugin::getInstance()->getSettings()->getAkismetKey();
        $request = Craft::$app->getRequest();

        try {
            $response = Craft::createGuzzleClient(['timeout' => 5])->post(sprintf('https://%s.rest.akismet.com/1.1/comment-check', rawurlencode($key)), [
                'form_params' => [
                    'blog' => \craft\helpers\UrlHelper::siteUrl(),
                    'user_ip' => $request->getIsConsoleRequest() ? '127.0.0.1' : (string)$request->getUserIP(),
                    'user_agent' => $request->getIsConsoleRequest() ? '' : (string)$request->getUserAgent(),
                    'comment_type' => $kind === self::KIND_TOPIC ? 'forum-post' : 'reply',
                    'comment_author' => (string)$user->username,
                    'comment_author_email' => (string)$user->email,
                    'comment_content' => $content,
                    'blog_charset' => 'UTF-8',
                ],
            ]);

            $answer = trim((string)$response->getBody());

            if ($answer !== 'true' && $answer !== 'false') {
                // "invalid" — a wrong key. Said without the key, and the post is let through.
                Craft::warning('Akismet did not accept the API key, so the post was allowed.', Plugin::LOG_CATEGORY);
            }

            return $answer === 'true';
        } catch (Throwable $e) {
            Craft::warning('Akismet could not be reached, so the post was allowed (' . $this->describe($e) . ').', Plugin::LOG_CATEGORY);

            return false;
        }
    }

    /**
     * Tell Akismet a moderator disagreed with it. Best effort; failures are logged and ignored.
     */
    public function reportToAkismet(Post $post, bool $isSpam): void
    {
        $key = Plugin::getInstance()->getSettings()->getAkismetKey();

        if ($key === '') {
            return;
        }

        $author = $post->getAuthor();

        try {
            Craft::createGuzzleClient(['timeout' => 5])->post(sprintf('https://%s.rest.akismet.com/1.1/%s', rawurlencode($key), $isSpam ? 'submit-spam' : 'submit-ham'), [
                'form_params' => [
                    'blog' => \craft\helpers\UrlHelper::siteUrl(),
                    'user_ip' => '127.0.0.1',
                    'comment_type' => 'reply',
                    'comment_author' => (string)$author?->username,
                    'comment_author_email' => (string)$author?->email,
                    'comment_content' => (string)$post->source,
                ],
            ]);
        } catch (Throwable $e) {
            Craft::warning('Could not send Akismet feedback (' . $this->describe($e) . ').', Plugin::LOG_CATEGORY);
        }
    }

    /**
     * An exception, safe to log: its class and, for an HTTP error, the status — never its message.
     *
     * The Akismet key is the *host name* of its API (`https://<key>.rest.akismet.com`), and
     * transport errors quote the URL, lower-cased or encoded, so redacting the key from the
     * message by string replacement is not reliable. Nothing of the message is kept.
     */
    public function describe(Throwable $e): string
    {
        $status = $e instanceof \GuzzleHttp\Exception\RequestException && $e->getResponse() !== null
            ? ' HTTP ' . $e->getResponse()->getStatusCode()
            : '';

        return get_class($e) . $status;
    }
}
