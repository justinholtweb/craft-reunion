<?php

declare(strict_types=1);

namespace justinholtweb\reunion\services;

use Craft;
use craft\base\Component;
use craft\elements\User;
use craft\web\UploadedFile;
use DateTime;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\events\PostEvent;
use justinholtweb\reunion\models\Forum;
use justinholtweb\reunion\models\Submission;
use justinholtweb\reunion\Plugin;
use RuntimeException;
use Throwable;
use yii\db\Exception as DbException;

/**
 * Starting topics, replying, editing and deleting — the only write paths members have.
 *
 * Controllers hand this the *values* (a forum the controller already looked up, a title, a body);
 * nothing here reads the request, and nothing the request says decides a state, an author or a
 * forum. Access is re-asked here even though the controller asked too, so a second caller (the
 * Twig API, a console import, another plugin) cannot skip it.
 *
 * The topic and its first post are saved in one transaction, so a topic never exists without its
 * opening message. A deadlock (another transaction holding forum rows in an unlucky order) is
 * retried with fresh elements, up to three times.
 */
class Posting extends Component
{
    public const EVENT_AFTER_POST = 'afterPost';

    private const RETRIES = 3;

    /**
     * @param array<string, mixed> $posted the raw body params, for the bot checks only
     * @param array<string, mixed> $extras `poll` => [question, options[], multiple, closesAt]
     * @param UploadedFile[] $files
     */
    public function startTopic(User $user, ?Forum $forum, string $title, string $source, array $posted = [], array $extras = [], array $files = []): Submission
    {
        $plugin = Plugin::getInstance();
        $result = new Submission();

        if ($forum === null || !$plugin->access->canStartTopic($forum, $user)) {
            $result->refusal = Craft::t('reunion', 'You can’t start a topic here.');

            return $result;
        }

        $title = $plugin->content->cleanTitle($title);
        $source = $plugin->content->normaliseSource($source);
        $this->validateSubmission($result, $source, $title, true);

        if (!$result->getIsOk()) {
            return $result;
        }

        if (($refusal = $plugin->spam->refusal($posted, $user, Spam::KIND_TOPIC)) !== null) {
            $result->refusal = $refusal;

            return $result;
        }

        [$state] = $plugin->spam->verdict($user, $forum, $title, $source, Spam::KIND_TOPIC);
        $result->state = $state;

        $this->withRetry(function() use ($user, $forum, $title, $source, $state, $result) {
            $topic = new Topic();
            $topic->forumId = (int)$forum->id;
            $topic->authorId = (int)$user->id;
            $topic->title = $title;
            $topic->state = $state;
            $topic->postedAt = new DateTime();

            if (!Craft::$app->getElements()->saveElement($topic)) {
                throw new RuntimeException(implode(' ', $topic->getErrorSummary(true)));
            }

            // The topic carries the verdict; its opening post is live inside it.
            $post = $this->newPost($user, $topic, $source, Post::STATE_LIVE);
            $post->postedAt = $topic->postedAt;

            if (!Craft::$app->getElements()->saveElement($post)) {
                throw new RuntimeException(implode(' ', $post->getErrorSummary(true)));
            }

            $result->topic = $topic;
            $result->post = $post;
        });

        if ($result->topic === null || $result->post === null) {
            $result->refusal = Craft::t('reunion', 'We couldn’t post that. Please try again in a moment.');

            return $result;
        }

        $this->afterPost($user, $result->topic, $result->post, true, $extras, $files);

        return $result;
    }

    /**
     * @param array<string, mixed> $posted
     * @param UploadedFile[] $files
     */
    public function reply(User $user, Topic $topic, string $source, array $posted = [], array $files = []): Submission
    {
        $plugin = Plugin::getInstance();
        $result = new Submission();
        $result->topic = $topic;

        if (!$plugin->access->canReply($topic, $user)) {
            $result->refusal = Craft::t('reunion', 'You can’t reply to this topic.');

            return $result;
        }

        $source = $plugin->content->normaliseSource($source);
        $this->validateSubmission($result, $source, null, false);

        if (!$result->getIsOk()) {
            return $result;
        }

        if (($refusal = $plugin->spam->refusal($posted, $user, Spam::KIND_REPLY)) !== null) {
            $result->refusal = $refusal;

            return $result;
        }

        [$state] = $plugin->spam->verdict($user, $topic->getForum() ?? new Forum(), '', $source, Spam::KIND_REPLY);
        $result->state = $state;

        $this->withRetry(function() use ($user, $topic, $source, $state, $result) {
            $post = $this->newPost($user, $topic, $source, $state);

            if (!Craft::$app->getElements()->saveElement($post)) {
                throw new RuntimeException(implode(' ', $post->getErrorSummary(true)));
            }

            $result->post = $post;
        });

        if ($result->post === null) {
            $result->refusal = Craft::t('reunion', 'We couldn’t post that. Please try again in a moment.');

            return $result;
        }

        $this->afterPost($user, $topic, $result->post, false, [], $files);

        return $result;
    }

    public function editPost(User $user, Post $post, string $source, ?string $title = null, ?string $reason = null): Submission
    {
        $plugin = Plugin::getInstance();
        $result = new Submission();
        $result->post = $post;
        $result->topic = $post->getTopic();

        if (!$plugin->access->canEditPost($post, $user)) {
            $result->refusal = Craft::t('reunion', 'You can’t edit this post.');

            return $result;
        }

        $source = $plugin->content->normaliseSource($source);
        $isFirst = $post->position === 1 && $title !== null;
        $title = $isFirst ? $plugin->content->cleanTitle((string)$title) : null;
        $this->validateSubmission($result, $source, $title, $isFirst);

        if (!$result->getIsOk()) {
            return $result;
        }

        $post->previousSource = $post->source;
        $post->source = $source;
        $post->editedAt = new DateTime();
        $post->editorId = (int)$user->id;
        $post->editCount++;
        $post->editReason = $reason;

        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            if (!Craft::$app->getElements()->saveElement($post)) {
                throw new RuntimeException(implode(' ', $post->getErrorSummary(true)));
            }

            if ($isFirst && $result->topic !== null && $title !== $result->topic->title) {
                $result->topic->title = $title;
                $result->topic->slug = null;

                if (!Craft::$app->getElements()->saveElement($result->topic)) {
                    throw new RuntimeException(implode(' ', $result->topic->getErrorSummary(true)));
                }
            }

            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollBack();
            Craft::error('Could not save a forum edit: ' . $e->getMessage(), Plugin::LOG_CATEGORY);
            $result->refusal = Craft::t('reunion', 'We couldn’t save that edit.');
        }

        return $result;
    }

    /** Trash a post (or, for the opening post, the whole topic). */
    public function deletePost(User $user, Post $post): bool
    {
        if (!Plugin::getInstance()->access->canDeletePost($post, $user)) {
            return false;
        }

        if ($post->position === 1) {
            $topic = $post->getTopic();

            return $topic !== null && Craft::$app->getElements()->deleteElement($topic);
        }

        return Craft::$app->getElements()->deleteElement($post);
    }

    // Internals
    // -------------------------------------------------------------------------

    private function newPost(User $user, Topic $topic, string $source, string $state): Post
    {
        $post = new Post();
        $post->topicId = (int)$topic->id;
        $post->authorId = (int)$user->id;
        $post->source = $source;
        $post->state = $state;
        $post->postedAt = new DateTime();
        $post->ipHash = $this->ipHash();
        $post->setTopic($topic);
        $post->setAuthor($user);

        return $post;
    }

    private function validateSubmission(Submission $result, string $source, ?string $title, bool $needsTitle): void
    {
        $settings = Plugin::getInstance()->getSettings();

        if ($needsTitle) {
            if ($title === null || mb_strlen($title) < 3) {
                $result->fail('title', Craft::t('reunion', 'Give the topic a title of at least three characters.'));
            }
        }

        if (mb_strlen($source) < 2) {
            $result->fail('body', Craft::t('reunion', 'Write something first.'));
        } elseif (mb_strlen($source) > $settings->maxPostLength) {
            $result->fail('body', Craft::t('reunion', 'That’s too long — the limit is {max} characters.', ['max' => $settings->maxPostLength]));
        }
    }

    /**
     * Run a write in its own transaction, retrying a deadlock or lock timeout.
     *
     * The callback builds fresh elements each time — an element that was half-saved in a rolled
     * back transaction still carries the ID it was given and would be "updated" on the retry.
     */
    private function withRetry(callable $work): void
    {
        $db = Craft::$app->getDb();

        for ($attempt = 1; $attempt <= self::RETRIES; $attempt++) {
            $transaction = $db->beginTransaction();

            try {
                $work();
                $transaction->commit();

                return;
            } catch (Throwable $e) {
                $transaction->rollBack();

                $retryable = $e instanceof DbException
                    && preg_match('/deadlock|lock wait timeout|40001|40P01|1213|1205|1305|savepoint/i', $e->getMessage());

                if (!$retryable || $attempt === self::RETRIES) {
                    Craft::error('Could not save a forum post: ' . $e->getMessage(), Plugin::LOG_CATEGORY);

                    return;
                }

                usleep(random_int(20000, 120000) * $attempt);
            }
        }
    }

    /**
     * Everything that follows a post but must not be able to undo it: subscriptions, read state,
     * trust, Pro extras, notifications, the event. Each is isolated, so a failing notification
     * never turns a saved post into an error page.
     *
     * @param array<string, mixed> $extras
     * @param UploadedFile[] $files
     */
    private function afterPost(User $user, Topic $topic, Post $post, bool $isNewTopic, array $extras, array $files): void
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();

        $steps = [
            'subscribe' => function() use ($plugin, $settings, $user, $topic, $isNewTopic) {
                if (($isNewTopic && $settings->autoSubscribeOwnTopics) || (!$isNewTopic && $settings->autoSubscribeOnReply)) {
                    $plugin->subscriptions->subscribeTopic($user, $topic);
                }
            },
            'read' => fn() => $plugin->reads->markRead($user, $topic, $post->position),
            'trust' => fn() => $plugin->members->refreshTrust($user),
            'poll' => function() use ($plugin, $user, $topic, $extras, $isNewTopic) {
                if ($isNewTopic && !empty($extras['poll'])) {
                    $plugin->polls->createForTopic($user, $topic, (array)$extras['poll']);
                }
            },
            'attachments' => function() use ($plugin, $user, $post, $files) {
                if ($files !== []) {
                    $plugin->attachments->attach($user, $post, $files);
                }
            },
            'notify' => fn() => $plugin->notifications->queueForPost($post, $isNewTopic),
        ];

        foreach ($steps as $name => $step) {
            try {
                $step();
            } catch (Throwable $e) {
                Craft::warning(sprintf('Reunion: the "%s" step after post %d failed: %s', $name, $post->id, $e->getMessage()), Plugin::LOG_CATEGORY);
            }
        }

        if ($this->hasEventHandlers(self::EVENT_AFTER_POST)) {
            $this->trigger(self::EVENT_AFTER_POST, new PostEvent(['topic' => $topic, 'post' => $post, 'isNewTopic' => $isNewTopic]));
        }
    }

    /** A salted hash of the poster's IP: enough to spot a sock puppet, not enough to identify anyone. */
    private function ipHash(): ?string
    {
        $request = Craft::$app->getRequest();

        if ($request->getIsConsoleRequest()) {
            return null;
        }

        $ip = (string)$request->getUserIP();

        return $ip === '' ? null : hash_hmac('sha256', $ip, Craft::$app->getConfig()->getGeneral()->securityKey);
    }
}
