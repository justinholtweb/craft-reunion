<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Services;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User;
use DateTime;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Events\Posted;
use JustinHoltWeb\Reunion\Models\Forum;
use JustinHoltWeb\Reunion\Models\Submission;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Support\Signer;
use PDOException;
use RuntimeException;
use Throwable;

use function CraftCms\Cms\t;

/**
 * Starting topics, replying, editing and deleting — the only write paths members have.
 *
 * Controllers hand this the *values* (a forum the controller already looked up, a title, a body);
 * nothing here reads the request (beyond the poster's IP, hashed), and nothing the request says
 * decides a state, an author or a forum. Access is re-asked here even though the controller asked
 * too, so a second caller (the template API, a console import, another plugin) cannot skip it.
 *
 * The topic and its first post are saved in one transaction, so a topic never exists without its
 * opening message. A deadlock (another transaction holding forum rows in an unlucky order) is
 * retried with fresh elements, up to three times.
 *
 * Topics and posts queue their search-index update rather than writing it in the save
 * (`updateSearchIndexImmediately = false`): Craft indexes inline after `afterSave()` on console
 * but before `afterRestore()` on restores, opposite lock orders that deadlocked concurrent posting.
 */
class Posting
{
    private const int RETRIES = 3;

    /**
     * @param  array<string, mixed>  $posted  the raw body params, for the bot checks only
     * @param  array<string, mixed>  $extras  `poll` => [question, options[], multiple, closesAt]
     * @param  array<UploadedFile>  $files
     */
    public function startTopic(User $user, ?Forum $forum, string $title, string $source, array $posted = [], array $extras = [], array $files = []): Submission
    {
        $plugin = Reunion::getInstance();
        $result = new Submission;

        if ($forum === null || ! $plugin->access->canStartTopic($forum, $user)) {
            $result->refusal = t('You can’t start a topic here.', category: 'reunion');

            return $result;
        }

        $title = $plugin->content->cleanTitle($title);
        $source = $plugin->content->normaliseSource($source);
        $this->validateSubmission($result, $source, $title, true);

        if (! $result->getIsOk()) {
            return $result;
        }

        if (($refusal = $plugin->spam->refusal($posted, $user, Spam::KIND_TOPIC)) !== null) {
            $result->refusal = $refusal;

            return $result;
        }

        [$state] = $plugin->spam->verdict($user, $forum, $title, $source, Spam::KIND_TOPIC);
        $result->state = $state;

        $this->withRetry(function () use ($user, $forum, $title, $source, $state, $result): void {
            $topic = new Topic;
            $topic->forumId = (int) $forum->id;
            $topic->authorId = (int) $user->id;
            $topic->title = $title;
            $topic->state = $state;
            $topic->postedAt = new DateTime;

            $this->save($topic);

            // The topic carries the verdict; its opening post is live inside it.
            $post = $this->newPost($user, $topic, $source, Post::STATE_LIVE);
            $post->postedAt = $topic->postedAt;

            $this->save($post);

            $result->topic = $topic;
            $result->post = $post;
        }, function () use ($result): void {
            $result->topic = null;
            $result->post = null;
        });

        if ($result->topic === null || $result->post === null) {
            $result->refusal = t('We couldn’t post that. Please try again in a moment.', category: 'reunion');

            return $result;
        }

        $this->afterPost($user, $result->topic, $result->post, true, $extras, $files);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $posted
     * @param  array<UploadedFile>  $files
     */
    public function reply(User $user, Topic $topic, string $source, array $posted = [], array $files = []): Submission
    {
        $plugin = Reunion::getInstance();
        $result = new Submission;
        $result->topic = $topic;

        if (! $plugin->access->canReply($topic, $user)) {
            $result->refusal = t('You can’t reply to this topic.', category: 'reunion');

            return $result;
        }

        $source = $plugin->content->normaliseSource($source);
        $this->validateSubmission($result, $source, null, false);

        if (! $result->getIsOk()) {
            return $result;
        }

        if (($refusal = $plugin->spam->refusal($posted, $user, Spam::KIND_REPLY)) !== null) {
            $result->refusal = $refusal;

            return $result;
        }

        [$state] = $plugin->spam->verdict($user, $topic->getForum() ?? new Forum, '', $source, Spam::KIND_REPLY);
        $result->state = $state;

        $this->withRetry(function () use ($user, $topic, $source, $state, $result): void {
            $post = $this->newPost($user, $topic, $source, $state);
            $this->save($post);
            $result->post = $post;
        }, function () use ($result): void {
            $result->post = null;
        });

        if ($result->post === null) {
            $result->refusal = t('We couldn’t post that. Please try again in a moment.', category: 'reunion');

            return $result;
        }

        $this->afterPost($user, $topic, $result->post, false, [], $files);

        return $result;
    }

    public function editPost(User $user, Post $post, string $source, ?string $title = null, ?string $reason = null): Submission
    {
        $plugin = Reunion::getInstance();
        $result = new Submission;
        $result->post = $post;
        $result->topic = $post->getTopic();

        if (! $plugin->access->canEditPost($post, $user)) {
            $result->refusal = t('You can’t edit this post.', category: 'reunion');

            return $result;
        }

        $source = $plugin->content->normaliseSource($source);
        $isFirst = $post->position === 1 && $title !== null;
        $title = $isFirst ? $plugin->content->cleanTitle((string) $title) : null;
        $this->validateSubmission($result, $source, $title, $isFirst);

        if (! $result->getIsOk()) {
            return $result;
        }

        // An edit goes through the content checks too, or a member could post something harmless,
        // wait for it to be approved, and then edit the spam in. Stricter only: an edit never
        // releases a held post.
        $topic = $result->topic;
        $forum = $topic?->getForum();
        $topicChanged = false;

        if ($forum !== null && ! $plugin->access->canModerate($forum, $user)) {
            [$state] = $plugin->spam->verdict(
                $user,
                $forum,
                (string) ($title ?? ($post->position === 1 ? $topic->title : '')),
                $source,
                $post->position === 1 ? Spam::KIND_TOPIC : Spam::KIND_REPLY,
                (int) $post->id,
            );
            $rank = [Post::STATE_LIVE => 0, Post::STATE_PENDING => 1, Post::STATE_SPAM => 2];

            // The topic carries the verdict for its opening post, which stays live inside it (as
            // when it was first posted), so approving the topic releases the whole thing.
            if ($post->position === 1) {
                if ($rank[$state] > ($rank[$topic->state] ?? 0)) {
                    $topic->state = $state;
                    $topicChanged = true;
                }
            } elseif ($rank[$state] > ($rank[$post->state] ?? 0)) {
                $post->state = $state;
            }
        }

        $result->state = $post->position === 1 && $topic !== null ? $topic->state : $post->state;
        $post->previousSource = $post->source;
        $post->source = $source;
        $post->editedAt = new DateTime;
        $post->editorId = (int) $user->id;
        $post->editCount++;
        $post->editReason = $reason;

        try {
            DB::transaction(function () use ($post, $isFirst, $title, $result, $topicChanged): void {
                $this->save($post);

                $topic = $result->topic;

                if ($isFirst && $topic !== null && $title !== $topic->title) {
                    $topic->title = $title;
                    $topic->slug = null;
                    $topicChanged = true;
                }

                // The title changed, or the verdict held the opening post and its topic with it.
                if ($topic !== null && $topicChanged) {
                    $this->save($topic);
                }
            });
        } catch (Throwable $e) {
            Log::error('Could not save a forum edit: '.$e->getMessage());
            $result->refusal = t('We couldn’t save that edit.', category: 'reunion');
        }

        return $result;
    }

    /** Trash a post (or, for the opening post, the whole topic). */
    public function deletePost(User $user, Post $post): bool
    {
        if (! Reunion::getInstance()->access->canDeletePost($post, $user)) {
            return false;
        }

        if ($post->position === 1) {
            $topic = $post->getTopic();

            return $topic !== null && Elements::deleteElement($topic);
        }

        return Elements::deleteElement($post);
    }

    // Internals
    // -------------------------------------------------------------------------

    private function newPost(User $user, Topic $topic, string $source, string $state): Post
    {
        $post = new Post;
        $post->topicId = (int) $topic->id;
        $post->authorId = (int) $user->id;
        $post->source = $source;
        $post->state = $state;
        $post->postedAt = new DateTime;
        $post->ipHash = $this->ipHash();
        $post->setTopic($topic);
        $post->setAuthor($user);

        return $post;
    }

    private function save(ElementInterface $element): void
    {
        if (! Elements::saveElement($element)) {
            throw new RuntimeException(implode(' ', $element->errors()->all()) ?: 'The element did not save.');
        }
    }

    private function validateSubmission(Submission $result, string $source, ?string $title, bool $needsTitle): void
    {
        $settings = Reunion::getInstance()->getSettings();

        if ($needsTitle) {
            if ($title === null || mb_strlen($title) < 3) {
                $result->fail('title', t('Give the topic a title of at least three characters.', category: 'reunion'));
            }
        }

        if (mb_strlen($source) < 2) {
            $result->fail('body', t('Write something first.', category: 'reunion'));
        } elseif (mb_strlen($source) > $settings->maxPostLength) {
            $result->fail('body', t('That’s too long — the limit is {max} characters.', ['max' => $settings->maxPostLength], category: 'reunion'));
        }
    }

    /**
     * Run a write in its own transaction, retrying a deadlock or lock timeout.
     *
     * The callback builds fresh elements each time — an element that was half-saved in a rolled
     * back transaction still carries the ID it was given and would be "updated" on the retry. The
     * reset callback clears anything the failed attempt left on the result.
     *
     * Inside someone else's transaction there is nothing to retry: a deadlock rolls back the outer
     * transaction too, so the first failure is final.
     *
     * @param  callable(): void  $work
     * @param  callable(): void  $reset
     */
    private function withRetry(callable $work, callable $reset): void
    {
        $nested = DB::transactionLevel() > 0;

        for ($attempt = 1; $attempt <= self::RETRIES; $attempt++) {
            try {
                DB::transaction($work);

                return;
            } catch (Throwable $e) {
                $reset();

                $retryable = ! $nested
                    && ($e instanceof QueryException || $e instanceof PDOException || $e instanceof DeadlockException)
                    && preg_match('/deadlock|lock wait timeout|40001|40P01|1213|1205|1305|savepoint|database is locked/i', $e->getMessage());

                if (! $retryable || $attempt === self::RETRIES) {
                    Log::error('Could not save a forum post: '.$e->getMessage());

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
     * @param  array<string, mixed>  $extras
     * @param  array<UploadedFile>  $files
     */
    private function afterPost(User $user, Topic $topic, Post $post, bool $isNewTopic, array $extras, array $files): void
    {
        $plugin = Reunion::getInstance();
        $settings = $plugin->getSettings();

        $steps = [
            'subscribe' => function () use ($plugin, $settings, $user, $topic, $isNewTopic): void {
                if (($isNewTopic && $settings->autoSubscribeOwnTopics) || (! $isNewTopic && $settings->autoSubscribeOnReply)) {
                    $plugin->subscriptions->subscribeTopic($user, $topic);
                }
            },
            'read' => fn () => $plugin->reads->markRead($user, $topic, $post->position),
            'trust' => fn () => $plugin->members->refreshTrust($user),
            'poll' => function () use ($plugin, $user, $topic, $extras, $isNewTopic): void {
                if ($isNewTopic && ! empty($extras['poll'])) {
                    $plugin->polls->createForTopic($user, $topic, (array) $extras['poll']);
                }
            },
            'attachments' => function () use ($plugin, $user, $post, $files): void {
                if ($files !== []) {
                    $plugin->attachments->attach($user, $post, $files);
                }
            },
            'notify' => fn () => $plugin->notifications->queueForPost($post, $isNewTopic),
        ];

        foreach ($steps as $name => $step) {
            try {
                $step();
            } catch (Throwable $e) {
                Log::warning(sprintf('Reunion: the "%s" step after post %d failed: %s', $name, $post->id, $e->getMessage()));
            }
        }

        if (Event::hasListeners(Posted::class)) {
            event(new Posted($topic, $post, $isNewTopic));
        }
    }

    /** A salted hash of the poster's IP: enough to spot a sock puppet, not enough to identify anyone. */
    private function ipHash(): ?string
    {
        if (app()->runningInConsole()) {
            return null;
        }

        $ip = (string) request()->ip();

        return $ip === '' ? null : Signer::hmac($ip);
    }
}
