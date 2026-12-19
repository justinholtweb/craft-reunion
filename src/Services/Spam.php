<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Services;

use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use DateTime;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Events\CheckingSpam;
use JustinHoltWeb\Reunion\Models\Forum;
use JustinHoltWeb\Reunion\Models\Settings;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Support\Signer;
use JustinHoltWeb\Reunion\Support\Table;
use Throwable;

use function CraftCms\Cms\t;

/**
 * The front door, in cost order.
 *
 * **Refusals** ({@see refusal()}) stop the request: a filled honeypot, a form submitted faster
 * than a person can type, and the throttles. Bots get one generic message; the throttles say what
 * they are, because they are the one refusal a real member needs to understand.
 *
 * **Verdicts** ({@see verdict()}) decide what happens to content that was let in: published,
 * held for review (`pending`), or filed as `spam`. A spammer is told their post was submitted for
 * review, which is true and tells them nothing. Last, the {@see CheckingSpam} event lets other
 * code weigh in — and only ever tighten the verdict.
 *
 * Akismet fails *open* on network errors. A forum must not stop working because Akismet is down.
 */
class Spam
{
    public const string KIND_TOPIC = 'topic';

    public const string KIND_REPLY = 'reply';

    public const string STAMP_FIELD = 'reunionStamp';

    /**
     * Whether to refuse this submission outright, and the message to show if so.
     *
     * @param  array<string, mixed>  $posted
     */
    public function refusal(array $posted, User $user, string $kind): ?string
    {
        $settings = Reunion::getInstance()->getSettings();

        if (trim((string) ($posted[$settings->getHoneypotField()] ?? '')) !== '' || ! $this->checkStamp($posted, $settings)) {
            Log::info(sprintf('Reunion refused a %s from user %d (bot check).', $kind, $user->id));

            return t('We couldn’t post that. Please try again in a moment.', category: 'reunion');
        }

        if ($user->admin || Reunion::getInstance()->access->isModerator($user)) {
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

        $stamp = $posted[self::STAMP_FIELD] ?? '';
        $rendered = is_string($stamp) ? Signer::verify($stamp) : null;

        return $rendered !== null && ctype_digit($rendered) && (time() - (int) $rendered) >= $settings->minSubmitSeconds;
    }

    /** When the form was rendered, signed (HMAC with the app key) so it can't be back-dated. */
    public function stamp(): string
    {
        return Signer::sign((string) time());
    }

    /**
     * The hidden fields every posting form carries: the signed stamp and the honeypot.
     */
    public function formFields(): HtmlString
    {
        $field = Reunion::getInstance()->getSettings()->getHoneypotField();
        $id = 'reunion-hp-'.$field;

        return new HtmlString(
            sprintf('<input type="hidden" name="%s" value="%s">', e(self::STAMP_FIELD), e($this->stamp()))
            .sprintf(
                '<div class="reunion-hp" aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden"><label for="%1$s">%2$s</label><input type="text" id="%1$s" name="%3$s" value="" autocomplete="off" tabindex="-1"></div>',
                e($id),
                e(t('Leave this empty', category: 'reunion')),
                e($field),
            ),
        );
    }

    /** bbPress's "seconds between posts", plus hourly caps — counted from the posts themselves. */
    private function throttle(User $user, string $kind, Settings $settings): ?string
    {
        $last = DB::table(Table::POSTS)->where('authorId', $user->id)->max('postedAt');

        if ($settings->minSecondsBetweenPosts > 0 && $last !== null) {
            $elapsed = time() - new DateTime($last.' UTC')->getTimestamp();

            if ($elapsed < $settings->minSecondsBetweenPosts) {
                return t('You’re posting too quickly. Please wait {seconds} seconds and try again.', [
                    'seconds' => $settings->minSecondsBetweenPosts - $elapsed,
                ], category: 'reunion');
            }
        }

        $since = Query::prepareDateForDb(new DateTime()->modify('-1 hour'));

        if ($kind === self::KIND_TOPIC && $settings->maxTopicsPerHour > 0) {
            $topics = DB::table(Table::TOPICS)->where('authorId', $user->id)->where('postedAt', '>=', $since)->count();

            if ($topics >= $settings->maxTopicsPerHour) {
                return t('You’ve started a lot of topics in the last hour. Please try again later.', category: 'reunion');
            }
        }

        if ($settings->maxPostsPerHour > 0) {
            $posts = DB::table(Table::POSTS)->where('authorId', $user->id)->where('postedAt', '>=', $since)->count();

            if ($posts >= $settings->maxPostsPerHour) {
                return t('You’ve posted a lot in the last hour. Please try again later.', category: 'reunion');
            }
        }

        return null;
    }

    /**
     * What to do with content that was let in: `live`, `pending` or `spam`, and why.
     *
     * For an edit (`$editingPostId`), only what the content says counts — duplicates (of other
     * posts), blocked words, the link cap, Akismet and listeners. The approval modes are about the
     * member, and already had their say when the post first went up.
     *
     * @return array{0: string, 1: ?string}
     */
    public function verdict(User $user, Forum $forum, string $title, string $source, string $kind, ?int $editingPostId = null): array
    {
        $plugin = Reunion::getInstance();
        $settings = $plugin->getSettings();

        if ($user->admin || $plugin->access->canModerate($forum, $user)) {
            return [Post::STATE_LIVE, null];
        }

        $state = Post::STATE_LIVE;
        $reason = null;

        // Duplicate: the same body from the same member in the last ten minutes.
        $recent = DB::table(Table::POSTS)
            ->where('authorId', $user->id)
            ->where('postedAt', '>=', Query::prepareDateForDb(new DateTime()->modify('-10 minutes')))
            ->when($editingPostId !== null, fn ($q) => $q->where('id', '!=', $editingPostId))
            ->pluck('source');

        foreach ($recent as $previous) {
            if (trim((string) $previous) === trim($source)) {
                return [Post::STATE_SPAM, 'duplicate'];
            }
        }

        // Blocked words, matched as whole words.
        $haystack = mb_strtolower($title."\n".$source);

        foreach ($settings->getBlockedWords() as $word) {
            if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($word, '/').'(?![\p{L}\p{N}])/u', $haystack)) {
                if ($settings->blockedWordsAction === 'spam') {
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
        if ($state === Post::STATE_LIVE && $editingPostId === null) {
            $trust = $plugin->members->trustLevel($user);
            $mode = $settings->getModerationMode();

            if ($mode === Settings::MODERATION_ALL) {
                [$state, $reason] = [Post::STATE_PENDING, 'moderationAll'];
            } elseif ($mode === Settings::MODERATION_FIRST && $trust < 2 && ! $this->hasApprovedPost($user)) {
                [$state, $reason] = [Post::STATE_PENDING, 'firstPost'];
            } elseif ($trust === 0 && $this->trustGates()) {
                [$state, $reason] = [Post::STATE_PENDING, 'trust0'];
            }
        }

        // Akismet.
        if ($settings->getAkismetKey() !== '' && $this->akismetSaysSpam($user, $title."\n\n".$source, $kind)) {
            [$state, $reason] = [Post::STATE_SPAM, 'akismet'];
        }

        if (Event::hasListeners(CheckingSpam::class)) {
            $event = new CheckingSpam($user, $forum, $title, $source, $kind, $state, $reason);
            event($event);

            // A listener can only tighten the verdict.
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
        $plugin = Reunion::getInstance();

        return $plugin->isPro() && $plugin->getSettings()->trustEnabled;
    }

    /** Whether the member already has a live post — "first post" moderation lets them through after one. */
    private function hasApprovedPost(User $user): bool
    {
        return DB::table(Table::POSTS)->where('authorId', $user->id)->where('state', Post::STATE_LIVE)->exists();
    }

    private function akismetSaysSpam(User $user, string $content, string $kind): bool
    {
        $key = Reunion::getInstance()->getSettings()->getAkismetKey();
        $console = app()->runningInConsole();

        try {
            $response = Http::timeout(5)->asForm()->post($this->akismetUrl($key, 'comment-check'), [
                'blog' => Url::siteUrl(),
                'user_ip' => $console ? '127.0.0.1' : (string) request()->ip(),
                'user_agent' => $console ? '' : (string) request()->userAgent(),
                'comment_type' => $kind === self::KIND_TOPIC ? 'forum-post' : 'reply',
                'comment_author' => (string) $user->username,
                'comment_author_email' => (string) $user->email,
                'comment_content' => $content,
                'blog_charset' => 'UTF-8',
            ]);

            if ($response->failed()) {
                Log::warning('Akismet answered '.$this->describeResponse($response).', so the post was allowed.');

                return false;
            }

            $answer = trim($response->body());

            if ($answer !== 'true' && $answer !== 'false') {
                // "invalid" — a wrong key. Said without the key, and the post is let through.
                Log::warning('Akismet did not accept the API key, so the post was allowed.');
            }

            return $answer === 'true';
        } catch (Throwable $e) {
            Log::warning('Akismet could not be reached, so the post was allowed ('.$this->describe($e).').');

            return false;
        }
    }

    /**
     * Tell Akismet a moderator disagreed with it. Best effort; failures are logged and ignored.
     */
    public function reportToAkismet(Post $post, bool $isSpam): void
    {
        $key = Reunion::getInstance()->getSettings()->getAkismetKey();

        if ($key === '') {
            return;
        }

        $author = $post->getAuthor();

        try {
            $response = Http::timeout(5)->asForm()->post($this->akismetUrl($key, $isSpam ? 'submit-spam' : 'submit-ham'), [
                'blog' => Url::siteUrl(),
                'user_ip' => '127.0.0.1',
                'comment_type' => 'reply',
                'comment_author' => (string) $author?->username,
                'comment_author_email' => (string) $author?->email,
                'comment_content' => (string) $post->source,
            ]);

            if ($response->failed()) {
                Log::warning('Could not send Akismet feedback ('.$this->describeResponse($response).').');
            }
        } catch (Throwable $e) {
            Log::warning('Could not send Akismet feedback ('.$this->describe($e).').');
        }
    }

    private function akismetUrl(string $key, string $method): string
    {
        return sprintf('https://%s.rest.akismet.com/1.1/%s', rawurlencode($key), $method);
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
        $status = $e instanceof RequestException ? ' HTTP '.$e->response->status() : '';

        return $e::class.$status;
    }

    private function describeResponse(Response $response): string
    {
        return 'HTTP '.$response->status();
    }
}
