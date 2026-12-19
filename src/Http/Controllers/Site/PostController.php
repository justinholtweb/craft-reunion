<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Http\Controllers\Site;

use CraftCms\Cms\Support\Flash;
use CraftCms\Cms\Support\Url;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Http\Controllers\Site\Concerns\HandlesWrites;
use JustinHoltWeb\Reunion\Models\Submission;
use JustinHoltWeb\Reunion\Reunion;

use function CraftCms\Cms\t;

/**
 * Every member write: POST only (`routes/actions.php`), signed in only, CSRF checked by the `web`
 * middleware group before any of this runs.
 *
 * **The request decides nothing it should not.** A forum or topic is looked up by ID and then
 * re-asked whether this member may write there; the author is the signed-in user, never a
 * parameter; the state is the spam pipeline's verdict, never a parameter. Body params other than
 * the ones named here are never read.
 *
 * Errors go back to the form through the session (post/redirect/get), so a refresh never
 * re-submits and the member's text is never lost: the values are flashed as Laravel old input,
 * the field errors as the error bag, and {@see ForumController::draft()} hands both to the form.
 */
class PostController
{
    use HandlesWrites;

    public function startTopic(Request $request): JsonResponse|RedirectResponse
    {
        $plugin = Reunion::getInstance();
        $me = $this->me();
        $forum = $plugin->forums->getForumById((int) $request->post('forumId'));
        $title = (string) $request->post('title', '');
        $body = (string) $request->post('body', '');

        $extras = [];
        $poll = $request->post('poll');

        if (is_array($poll) && trim((string) ($poll['question'] ?? '')) !== '' && $plugin->allows('polls')) {
            $extras['poll'] = [
                'question' => (string) $poll['question'],
                'options' => (string) ($poll['options'] ?? ''),
                'multiple' => ! empty($poll['multiple']),
                'closesAt' => $poll['closesAt'] ?? null,
            ];
        }

        $values = ['title' => $title, 'body' => $body, 'forumId' => $forum?->id];
        $files = $this->files($request);

        if ($files !== [] && ($problems = $plugin->attachments->validateFiles($files)) !== []) {
            return $this->failed($request, new Submission()->fail('attachments', implode(' ', $problems)), $values);
        }

        $result = $plugin->posting->startTopic($me, $forum, $title, $body, $this->posted($request), $extras, $files);

        if (! $result->getIsOk() || $result->topic === null) {
            return $this->failed($request, $result, $values);
        }

        return $this->succeeded($request, $result, (string) $result->topic->getUrl());
    }

    public function reply(Request $request): JsonResponse|RedirectResponse
    {
        $plugin = Reunion::getInstance();
        $me = $this->me();
        $topic = $this->topic((int) $this->required($request, 'topicId'));
        $body = (string) $request->post('body', '');
        $values = ['body' => $body, 'topicId' => $topic->id];
        $files = $this->files($request);

        if ($files !== [] && ($problems = $plugin->attachments->validateFiles($files)) !== []) {
            return $this->failed($request, new Submission()->fail('attachments', implode(' ', $problems)), $values);
        }

        $result = $plugin->posting->reply($me, $topic, $body, $this->posted($request), $files);

        if (! $result->getIsOk() || $result->post === null) {
            return $this->failed($request, $result, $values);
        }

        return $this->succeeded($request, $result, (string) $result->post->getUrl());
    }

    public function edit(Request $request): JsonResponse|RedirectResponse
    {
        $plugin = Reunion::getInstance();
        $me = $this->me();
        $post = $this->post((int) $this->required($request, 'postId'));
        $body = (string) $request->post('body', '');
        // Present-but-blank is a blank title (refused for an opening post), not "leave it alone":
        // Laravel has already turned the empty string into null.
        $title = $request->has('title') ? (string) $request->post('title') : null;
        $reason = trim((string) $request->post('reason', ''));

        $result = $plugin->posting->editPost($me, $post, $body, $title, $reason !== '' ? $reason : null);

        if (! $result->getIsOk()) {
            return $this->failed($request, $result, ['body' => $body, 'title' => $title, 'postId' => $post->id]);
        }

        return $this->asSuccessOr($request, ['postId' => $post->id], (string) $post->getUrl(), t('Post updated.', category: 'reunion'));
    }

    public function delete(Request $request): JsonResponse|RedirectResponse
    {
        $me = $this->me();
        $post = $this->post((int) $this->required($request, 'postId'));
        $topic = $post->getTopic();

        if (! Reunion::getInstance()->posting->deletePost($me, $post)) {
            return $this->asFailureOr($request, t('You can’t delete this post.', category: 'reunion'));
        }

        $back = $post->position === 1 ? (string) $topic?->getForum()?->getUrl() : (string) $topic?->getUrl();

        return $this->asSuccessOr($request, ['deleted' => true], $back, t('Post deleted.', category: 'reunion'));
    }

    // Following
    // -------------------------------------------------------------------------

    public function subscribe(Request $request): JsonResponse|RedirectResponse
    {
        $plugin = Reunion::getInstance();
        $me = $this->me();
        $on = (bool) $request->post('on', true);
        $subs = $plugin->subscriptions;

        if (($topicId = (int) $request->post('topicId')) > 0) {
            $topic = $this->topic($topicId);
            $on ? $subs->subscribeTopic($me, $topic) : $subs->unsubscribeTopic($me, $topic);
            $back = (string) $topic->getUrl();
        } else {
            $forum = $plugin->forums->getForumById((int) $this->required($request, 'forumId'));

            if ($forum === null || ! $plugin->access->canView($forum, $me)) {
                abort(404);
            }

            $on ? $subs->subscribeForum($me, $forum) : $subs->unsubscribeForum($me, $forum);
            $back = (string) $forum->getUrl();
        }

        $message = $on ? t('You’ll be emailed about new posts.', category: 'reunion') : t('You’ve stopped following.', category: 'reunion');

        return $this->asSuccessOr($request, ['subscribed' => $on], $back, $message);
    }

    public function favourite(Request $request): JsonResponse|RedirectResponse
    {
        $me = $this->me();
        $topic = $this->topic((int) $this->required($request, 'topicId'));
        $on = (bool) $request->post('on', true);
        $subs = Reunion::getInstance()->subscriptions;
        $on ? $subs->favourite($me, $topic) : $subs->unfavourite($me, $topic);

        return $this->asSuccessOr($request, ['favourite' => $on], (string) $topic->getUrl());
    }

    public function preferences(Request $request): JsonResponse|RedirectResponse
    {
        $plugin = Reunion::getInstance();
        $me = $this->me();
        $digest = (string) $request->post('digest', '');

        $plugin->members->savePreferences(
            $me,
            (string) $request->post('signature', ''),
            $digest !== '' && $plugin->allows('digests') ? $digest : null,
        );

        return $this->asSuccessOr($request, [], (string) $plugin->members->profileUrl($me), t('Preferences saved.', category: 'reunion'));
    }

    // Pro: reports, reactions, polls, answers
    // -------------------------------------------------------------------------

    public function report(Request $request): JsonResponse|RedirectResponse
    {
        $me = $this->me();
        $post = $this->post((int) $this->required($request, 'postId'));
        $note = $request->post('note');
        $ok = Reunion::getInstance()->reports->report($post, $me, (string) $request->post('reason', 'other'), is_string($note) ? $note : null);

        if (! $ok) {
            return $this->asFailureOr($request, t('That couldn’t be reported.', category: 'reunion'));
        }

        return $this->asSuccessOr($request, ['reported' => true], (string) $post->getTopic()?->getUrl(), t('Thanks — a moderator will take a look.', category: 'reunion'));
    }

    public function react(Request $request): JsonResponse|RedirectResponse
    {
        $me = $this->me();
        $post = $this->post((int) $this->required($request, 'postId'));
        $added = Reunion::getInstance()->reactions->toggle($post, $me, (string) $this->required($request, 'reaction'));

        if ($added === null) {
            return $this->asFailureOr($request, t('You can’t react to this post.', category: 'reunion'));
        }

        return $this->asSuccessOr($request, ['added' => $added], (string) $post->getUrl());
    }

    public function vote(Request $request): JsonResponse|RedirectResponse
    {
        $me = $this->me();
        $topic = $this->topic((int) $this->required($request, 'topicId'));
        $options = array_map(intval(...), array_values((array) $request->post('options', [])));

        if (! Reunion::getInstance()->polls->vote($topic, $me, $options)) {
            return $this->asFailureOr($request, t('Your vote couldn’t be counted.', category: 'reunion'));
        }

        return $this->asSuccessOr($request, ['voted' => true], (string) $topic->getUrl(), t('Thanks for voting.', category: 'reunion'));
    }

    public function accept(Request $request): JsonResponse|RedirectResponse
    {
        $plugin = Reunion::getInstance();
        $me = $this->me();

        if (($postId = (int) $request->post('postId')) > 0) {
            $post = $this->post($postId);
            $ok = $plugin->moderation->acceptAnswer($post, $me);
            $back = (string) $post->getUrl();
        } else {
            $topic = $this->topic((int) $this->required($request, 'topicId'));
            $ok = $plugin->moderation->unacceptAnswer($topic, $me);
            $back = (string) $topic->getUrl();
        }

        return $ok ? $this->asSuccessOr($request, [], $back) : $this->asFailureOr($request, t('That couldn’t be changed.', category: 'reunion'));
    }

    // Helpers
    // -------------------------------------------------------------------------

    private function topic(int $id): Topic
    {
        /** @var Topic|null $topic */
        $topic = Topic::find()->id($id)->status(null)->one();

        if ($topic === null || ! Reunion::getInstance()->access->canViewTopic($topic, $this->me())) {
            abort(404);
        }

        return $topic;
    }

    private function post(int $id): Post
    {
        /** @var Post|null $post */
        $post = Post::find()->id($id)->status(null)->one();

        if ($post === null || ! Reunion::getInstance()->access->canViewPost($post, $this->me())) {
            abort(404);
        }

        return $post;
    }

    /** @return array<string, mixed> the body params, for the spam checks (honeypot, stamp) */
    private function posted(Request $request): array
    {
        /** @var array<string, mixed> */
        return $request->post();
    }

    /** @return list<UploadedFile> only from the form's own input, and only when attachments are on */
    private function files(Request $request): array
    {
        if (! Reunion::getInstance()->attachments->isAvailable()) {
            return [];
        }

        // Laravel has already dropped the empty slots (UPLOAD_ERR_NO_FILE) of `attachments[]`; a
        // crafted nested `attachments[][]` is ignored rather than handed on.
        $files = [];

        foreach (Arr::wrap($request->allFiles()['attachments'] ?? []) as $file) {
            if ($file instanceof UploadedFile) { // @phpstan-ignore instanceof.alwaysTrue (the docblock is wrong for nested input)
                $files[] = $file;
            }
        }

        return $files;
    }

    private function succeeded(Request $request, Submission $result, string $url): JsonResponse|RedirectResponse
    {
        if ($this->wantsJson($request)) {
            return response()->json([
                'success' => true,
                'held' => $result->getIsHeld(),
                'url' => $url,
                'topicId' => $result->topic?->id,
                'postId' => $result->post?->id,
            ]);
        }

        Flash::success($result->state === Post::STATE_LIVE
            ? t('Posted.', category: 'reunion')
            // Held and spam read the same to the poster.
            : t('Thanks — your post will appear once a moderator has looked at it.', category: 'reunion'));

        if ($result->state !== Post::STATE_LIVE && $result->topic !== null && $result->post?->position === 1) {
            // A held topic: back to the forum, since the topic page would only say "waiting".
            $url = (string) $result->topic->getForum()?->getUrl();
        }

        return redirect($url !== '' ? $url : Url::siteUrl());
    }

    /** @param array<string, mixed> $values */
    private function failed(Request $request, Submission $result, array $values): JsonResponse|RedirectResponse
    {
        if ($this->wantsJson($request)) {
            return response()->json(['success' => false, 'errors' => $result->errors, 'message' => $result->refusal]);
        }

        // The marker that tells the next page there is a draft; the values and errors travel as
        // Laravel's old input and error bag.
        session()->flash(ForumController::DRAFT_KEY, ['refusal' => $result->refusal]);

        if ($result->refusal !== null) {
            Flash::error($result->refusal);
        }

        $response = $this->back($request)->withInput(array_filter($values, static fn ($v) => $v !== null));
        $errors = array_filter($result->errors);

        return $errors !== [] ? $response->withErrors($errors) : $response;
    }

    /** @param array<string, mixed> $data */
    private function asSuccessOr(Request $request, array $data, string $url, ?string $message = null): JsonResponse|RedirectResponse
    {
        if ($this->wantsJson($request)) {
            return response()->json(['success' => true] + $data);
        }

        if ($message !== null) {
            Flash::success($message);
        }

        return redirect($url !== '' ? $url : Url::siteUrl());
    }

    private function asFailureOr(Request $request, string $message): JsonResponse|RedirectResponse
    {
        if ($this->wantsJson($request)) {
            return response()->json(['success' => false, 'message' => $message], 400);
        }

        Flash::error($message);

        return $this->back($request);
    }
}
