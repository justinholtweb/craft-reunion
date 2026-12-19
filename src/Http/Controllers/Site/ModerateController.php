<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Http\Controllers\Site;

use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\Support\Flash;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use DateInterval;
use DateTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Http\Controllers\Site\Concerns\HandlesWrites;
use JustinHoltWeb\Reunion\Reunion;

use function CraftCms\Cms\t;

/**
 * Moderator actions, from the front-end mod bar and from the control panel alike — both post to
 * `actions/reunion/moderate/*` (the site and CP action prefixes of `routes/actions.php`).
 *
 * POST only and signed in only, and the member must moderate *somewhere* to get any further. Each
 * action is then decided by the moderation service against the *element's* forum — being a
 * moderator somewhere is not being a moderator here — and a refusal is a 403, never a silent
 * no-op.
 */
class ModerateController
{
    use HandlesWrites;
    use RespondsWithFlash;

    /** The signed-in moderator; a 403 for anyone who moderates nowhere. */
    private function moderator(): User
    {
        $user = $this->me();

        if (! Reunion::getInstance()->access->isModerator($user)) {
            abort(403);
        }

        return $user;
    }

    private function topic(Request $request): Topic
    {
        /** @var Topic|null $topic */
        $topic = Topic::find()->id((int) $this->required($request, 'topicId'))->status(null)->trashed(null)->one();

        if ($topic === null) {
            abort(404);
        }

        return $topic;
    }

    private function post(Request $request): Post
    {
        /** @var Post|null $post */
        $post = Post::find()->id((int) $this->required($request, 'postId'))->status(null)->trashed(null)->one();

        if ($post === null) {
            abort(404);
        }

        return $post;
    }

    private function user(Request $request): User
    {
        return Users::getUserById((int) $this->required($request, 'userId')) ?? abort(404);
    }

    private function done(Request $request, bool $ok, string $message, ?string $fallback = null): JsonResponse|RedirectResponse
    {
        if (! $ok) {
            abort(403, t('That moderation action wasn’t allowed.', category: 'reunion'));
        }

        if ($this->wantsJson($request)) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        Flash::success($message);

        // An encrypted `redirect` param (Twig `redirectInput()`) is honoured; otherwise go back.
        if ($request->post('redirect') !== null && ($posted = $this->getPostedRedirectUrl()) !== null) {
            return redirect($posted);
        }

        return redirect($fallback ?: ((string) $request->headers->get('referer') ?: Url::siteUrl()));
    }

    public function state(Request $request): JsonResponse|RedirectResponse
    {
        $me = $this->moderator();
        $state = (string) $this->required($request, 'state');
        $moderation = Reunion::getInstance()->moderation;

        $ok = $request->post('postId')
            ? $moderation->setPostState($this->post($request), $state, $me)
            : $moderation->setTopicState($this->topic($request), $state, $me);

        return $this->done($request, $ok, t('Updated.', category: 'reunion'));
    }

    public function close(Request $request): JsonResponse|RedirectResponse
    {
        $me = $this->moderator();
        $closed = (bool) $request->post('closed', true);

        return $this->done(
            $request,
            Reunion::getInstance()->moderation->setClosed($this->topic($request), $closed, $me),
            $closed ? t('Topic closed.', category: 'reunion') : t('Topic reopened.', category: 'reunion'),
        );
    }

    public function stick(Request $request): JsonResponse|RedirectResponse
    {
        $me = $this->moderator();

        return $this->done(
            $request,
            Reunion::getInstance()->moderation->setStickiness($this->topic($request), (int) $request->post('stickiness', 1), $me),
            t('Updated.', category: 'reunion'),
        );
    }

    public function move(Request $request): JsonResponse|RedirectResponse
    {
        $me = $this->moderator();
        $plugin = Reunion::getInstance();
        $topic = $this->topic($request);
        $target = $plugin->forums->getForumById((int) $this->required($request, 'forumId'));

        return $this->done($request, $plugin->moderation->moveTopic($topic, $target, $me), t('Topic moved.', category: 'reunion'), (string) $topic->getUrl());
    }

    public function trash(Request $request): JsonResponse|RedirectResponse
    {
        $me = $this->moderator();
        $moderation = Reunion::getInstance()->moderation;

        if ($request->post('postId')) {
            $post = $this->post($request);
            $topic = $post->getTopic();
            $fallback = $post->position === 1 ? (string) $topic?->getForum()?->getUrl() : (string) $topic?->getUrl();

            return $this->done($request, $moderation->trash($post, $me), t('Post moved to the trash.', category: 'reunion'), $fallback);
        }

        $topic = $this->topic($request);

        return $this->done($request, $moderation->trash($topic, $me), t('Topic moved to the trash.', category: 'reunion'), (string) $topic->getForum()?->getUrl());
    }

    public function restore(Request $request): JsonResponse|RedirectResponse
    {
        $me = $this->moderator();
        $element = $request->post('postId') ? $this->post($request) : $this->topic($request);

        return $this->done($request, Reunion::getInstance()->moderation->restore($element, $me), t('Restored.', category: 'reunion'));
    }

    public function ban(Request $request): JsonResponse|RedirectResponse
    {
        $me = $this->moderator();
        $member = $this->user($request);
        $days = (int) $request->post('days', 0);
        $until = $days > 0 ? new DateTime()->add(new DateInterval("P{$days}D")) : null;
        $reason = trim((string) $request->post('reason', ''));

        return $this->done(
            $request,
            Reunion::getInstance()->moderation->ban($member, $me, $reason !== '' ? $reason : null, $until),
            t('{name} is banned from posting.', ['name' => $member->username], category: 'reunion'),
        );
    }

    public function unban(Request $request): JsonResponse|RedirectResponse
    {
        $me = $this->moderator();
        $member = $this->user($request);

        return $this->done($request, Reunion::getInstance()->moderation->unban($member, $me), t('Ban lifted.', category: 'reunion'));
    }

    public function trust(Request $request): JsonResponse|RedirectResponse
    {
        $me = $this->moderator();
        $member = $this->user($request);
        $plugin = Reunion::getInstance();

        if (! $plugin->allows('trustLevels') || ! $plugin->access->canModerateEverywhere($me)) {
            abort(403);
        }

        // Blank (null, once Laravel has converted the empty string) clears the override.
        $level = $request->post('level');
        $plugin->members->setTrustLevel($member, $level === null ? null : (int) $level);

        return $this->done($request, true, t('Trust level updated.', category: 'reunion'));
    }

    public function merge(Request $request): JsonResponse|RedirectResponse
    {
        $me = $this->moderator();
        $source = $this->topic($request);
        /** @var Topic|null $target */
        $target = Topic::find()->id((int) $this->required($request, 'targetId'))->status(null)->one();

        if ($target === null) {
            abort(404);
        }

        return $this->done($request, Reunion::getInstance()->moderation->merge($source, $target, $me), t('Topics merged.', category: 'reunion'), (string) $target->getUrl());
    }

    public function split(Request $request): JsonResponse|RedirectResponse
    {
        $me = $this->moderator();
        $plugin = Reunion::getInstance();
        $source = $this->topic($request);
        $postIds = array_map(intval(...), array_values((array) $request->post('postIds', [])));
        $forum = ($forumId = (int) $request->post('forumId')) > 0 ? $plugin->forums->getForumById($forumId) : null;
        $topic = $plugin->moderation->split($source, $postIds, (string) $request->post('title', ''), $forum, $me);

        return $this->done($request, $topic !== null, t('Replies split into a new topic.', category: 'reunion'), (string) $topic?->getUrl());
    }

    public function resolveReport(Request $request): JsonResponse|RedirectResponse
    {
        $me = $this->moderator();
        $post = $this->post($request);

        return $this->done(
            $request,
            Reunion::getInstance()->reports->resolve($post, (string) $this->required($request, 'status'), $me),
            t('Report resolved.', category: 'reunion'),
        );
    }
}
