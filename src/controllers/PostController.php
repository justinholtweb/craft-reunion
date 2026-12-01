<?php

declare(strict_types=1);

namespace justinholtweb\reunion\controllers;

use Craft;
use craft\elements\User;
use craft\web\Controller;
use craft\web\UploadedFile;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\models\Submission;
use justinholtweb\reunion\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Every member write: POST only, signed in only, CSRF checked by Craft before any of this runs.
 *
 * **The request decides nothing it should not.** A forum or topic is looked up by ID and then
 * re-asked whether this member may write there; the author is the signed-in user, never a
 * parameter; the state is the spam pipeline's verdict, never a parameter. Body params other than
 * the ones named here are never read.
 *
 * Errors go back to the form through the session (post/redirect/get), so a refresh never
 * re-submits and the member's text is never lost.
 */
class PostController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requirePostRequest();
        $this->requireLogin();

        return true;
    }

    private function me(): User
    {
        /** @var User $user */
        $user = Craft::$app->getUser()->getIdentity();

        return $user;
    }

    public function actionStartTopic(): ?Response
    {
        $plugin = Plugin::getInstance();
        $forum = $plugin->forums->getForumById((int)$this->request->getBodyParam('forumId'));
        $title = (string)$this->request->getBodyParam('title', '');
        $body = (string)$this->request->getBodyParam('body', '');

        $extras = [];
        $poll = $this->request->getBodyParam('poll');

        if (is_array($poll) && trim((string)($poll['question'] ?? '')) !== '' && $plugin->allows('polls')) {
            $extras['poll'] = [
                'question' => (string)$poll['question'],
                'options' => (string)($poll['options'] ?? ''),
                'multiple' => !empty($poll['multiple']),
                'closesAt' => $poll['closesAt'] ?? null,
            ];
        }

        $files = $this->files();

        if ($files !== [] && ($problems = $plugin->attachments->validateFiles($files)) !== []) {
            return $this->failed((new Submission())->fail('attachments', implode(' ', $problems)), ['title' => $title, 'body' => $body, 'forumId' => $forum?->id]);
        }

        $result = $plugin->posting->startTopic($this->me(), $forum, $title, $body, $this->request->getBodyParams(), $extras, $files);

        if (!$result->getIsOk() || $result->topic === null) {
            return $this->failed($result, ['title' => $title, 'body' => $body, 'forumId' => $forum?->id]);
        }

        return $this->succeeded($result, (string)$result->topic->getUrl());
    }

    public function actionReply(): ?Response
    {
        $plugin = Plugin::getInstance();
        $topic = $this->topic((int)$this->request->getRequiredBodyParam('topicId'));
        $body = (string)$this->request->getBodyParam('body', '');
        $files = $this->files();

        if ($files !== [] && ($problems = $plugin->attachments->validateFiles($files)) !== []) {
            return $this->failed((new Submission())->fail('attachments', implode(' ', $problems)), ['body' => $body, 'topicId' => $topic->id]);
        }

        $result = $plugin->posting->reply($this->me(), $topic, $body, $this->request->getBodyParams(), $files);

        if (!$result->getIsOk() || $result->post === null) {
            return $this->failed($result, ['body' => $body, 'topicId' => $topic->id]);
        }

        return $this->succeeded($result, (string)$result->post->getUrl());
    }

    public function actionEdit(): ?Response
    {
        $plugin = Plugin::getInstance();
        $post = $this->post((int)$this->request->getRequiredBodyParam('postId'));
        $title = $this->request->getBodyParam('title');

        $result = $plugin->posting->editPost(
            $this->me(),
            $post,
            (string)$this->request->getBodyParam('body', ''),
            $title !== null ? (string)$title : null,
            ($reason = trim((string)$this->request->getBodyParam('reason', ''))) !== '' ? $reason : null,
        );

        if (!$result->getIsOk()) {
            return $this->failed($result, ['body' => (string)$this->request->getBodyParam('body', ''), 'title' => $title, 'postId' => $post->id]);
        }

        Craft::$app->getSession()->setNotice(Craft::t('reunion', 'Post updated.'));

        return $this->asSuccessOr(['postId' => $post->id], (string)$post->getUrl());
    }

    public function actionDelete(): ?Response
    {
        $post = $this->post((int)$this->request->getRequiredBodyParam('postId'));
        $topic = $post->getTopic();

        if (!Plugin::getInstance()->posting->deletePost($this->me(), $post)) {
            return $this->asFailureOr(Craft::t('reunion', 'You can’t delete this post.'));
        }

        Craft::$app->getSession()->setNotice(Craft::t('reunion', 'Post deleted.'));
        $back = $post->position === 1 ? (string)$topic?->getForum()?->getUrl() : (string)$topic?->getUrl();

        return $this->asSuccessOr(['deleted' => true], $back);
    }

    // Following
    // -------------------------------------------------------------------------

    public function actionSubscribe(): ?Response
    {
        $plugin = Plugin::getInstance();
        $on = (bool)$this->request->getBodyParam('on', true);
        $subs = $plugin->subscriptions;

        if (($topicId = (int)$this->request->getBodyParam('topicId')) > 0) {
            $topic = $this->topic($topicId);
            $on ? $subs->subscribeTopic($this->me(), $topic) : $subs->unsubscribeTopic($this->me(), $topic);
            $back = (string)$topic->getUrl();
        } else {
            $forum = $plugin->forums->getForumById((int)$this->request->getRequiredBodyParam('forumId'));

            if ($forum === null || !$plugin->access->canView($forum, $this->me())) {
                throw new NotFoundHttpException();
            }

            $on ? $subs->subscribeForum($this->me(), $forum) : $subs->unsubscribeForum($this->me(), $forum);
            $back = (string)$forum->getUrl();
        }

        Craft::$app->getSession()->setNotice($on ? Craft::t('reunion', 'You’ll be emailed about new posts.') : Craft::t('reunion', 'You’ve stopped following.'));

        return $this->asSuccessOr(['subscribed' => $on], $back);
    }

    public function actionFavourite(): ?Response
    {
        $topic = $this->topic((int)$this->request->getRequiredBodyParam('topicId'));
        $on = (bool)$this->request->getBodyParam('on', true);
        $subs = Plugin::getInstance()->subscriptions;
        $on ? $subs->favourite($this->me(), $topic) : $subs->unfavourite($this->me(), $topic);

        return $this->asSuccessOr(['favourite' => $on], (string)$topic->getUrl());
    }

    public function actionPreferences(): ?Response
    {
        $plugin = Plugin::getInstance();
        $digest = (string)$this->request->getBodyParam('digest', '');

        $plugin->members->savePreferences(
            $this->me(),
            (string)$this->request->getBodyParam('signature', ''),
            $digest !== '' && $plugin->allows('digests') ? $digest : null,
        );

        Craft::$app->getSession()->setNotice(Craft::t('reunion', 'Preferences saved.'));

        return $this->asSuccessOr([], (string)$plugin->members->profileUrl($this->me()));
    }

    // Pro: reports, reactions, polls, answers
    // -------------------------------------------------------------------------

    public function actionReport(): ?Response
    {
        $post = $this->post((int)$this->request->getRequiredBodyParam('postId'));
        $ok = Plugin::getInstance()->reports->report($post, $this->me(), (string)$this->request->getBodyParam('reason', 'other'), $this->request->getBodyParam('note'));

        if (!$ok) {
            return $this->asFailureOr(Craft::t('reunion', 'That couldn’t be reported.'));
        }

        Craft::$app->getSession()->setNotice(Craft::t('reunion', 'Thanks — a moderator will take a look.'));

        return $this->asSuccessOr(['reported' => true], (string)$post->getTopic()?->getUrl());
    }

    public function actionReact(): ?Response
    {
        $post = $this->post((int)$this->request->getRequiredBodyParam('postId'));
        $added = Plugin::getInstance()->reactions->toggle($post, $this->me(), (string)$this->request->getRequiredBodyParam('reaction'));

        if ($added === null) {
            return $this->asFailureOr(Craft::t('reunion', 'You can’t react to this post.'));
        }

        return $this->asSuccessOr(['added' => $added], (string)$post->getUrl());
    }

    public function actionVote(): ?Response
    {
        $topic = $this->topic((int)$this->request->getRequiredBodyParam('topicId'));
        $options = (array)$this->request->getBodyParam('options', []);

        if (!Plugin::getInstance()->polls->vote($topic, $this->me(), array_map('intval', $options))) {
            return $this->asFailureOr(Craft::t('reunion', 'Your vote couldn’t be counted.'));
        }

        Craft::$app->getSession()->setNotice(Craft::t('reunion', 'Thanks for voting.'));

        return $this->asSuccessOr(['voted' => true], (string)$topic->getUrl());
    }

    public function actionAccept(): ?Response
    {
        $plugin = Plugin::getInstance();

        if (($postId = (int)$this->request->getBodyParam('postId')) > 0) {
            $post = $this->post($postId);
            $ok = $plugin->moderation->acceptAnswer($post, $this->me());
            $back = (string)$post->getUrl();
        } else {
            $topic = $this->topic((int)$this->request->getRequiredBodyParam('topicId'));
            $ok = $plugin->moderation->unacceptAnswer($topic, $this->me());
            $back = (string)$topic->getUrl();
        }

        return $ok ? $this->asSuccessOr([], $back) : $this->asFailureOr(Craft::t('reunion', 'That couldn’t be changed.'));
    }

    // Helpers
    // -------------------------------------------------------------------------

    private function topic(int $id): Topic
    {
        $topic = Topic::find()->id($id)->status(null)->one();

        if ($topic === null || !Plugin::getInstance()->access->canViewTopic($topic, $this->me())) {
            throw new NotFoundHttpException();
        }

        return $topic;
    }

    private function post(int $id): Post
    {
        $post = Post::find()->id($id)->status(null)->one();

        if ($post === null || !Plugin::getInstance()->access->canViewPost($post, $this->me())) {
            throw new NotFoundHttpException();
        }

        return $post;
    }

    /** @return UploadedFile[] only from the form's own input, and only when attachments are on */
    private function files(): array
    {
        if (!Plugin::getInstance()->attachments->isAvailable()) {
            return [];
        }

        return array_values(array_filter(UploadedFile::getInstancesByName('attachments'), static fn(UploadedFile $f) => $f->error !== UPLOAD_ERR_NO_FILE));
    }

    private function succeeded(Submission $result, string $url): Response
    {
        $session = Craft::$app->getSession();

        if ($result->state === Post::STATE_LIVE) {
            $session->setNotice(Craft::t('reunion', 'Posted.'));
        } else {
            // Held and spam read the same to the poster.
            $session->setNotice(Craft::t('reunion', 'Thanks — your post will appear once a moderator has looked at it.'));
        }

        if ($this->request->getAcceptsJson()) {
            return $this->asJson([
                'success' => true,
                'held' => $result->getIsHeld(),
                'url' => $url,
                'topicId' => $result->topic?->id,
                'postId' => $result->post?->id,
            ]);
        }

        if ($result->state !== Post::STATE_LIVE && $result->topic !== null && $result->post?->position === 1) {
            // A held topic: back to the forum, since the topic page would only say "waiting".
            $url = (string)$result->topic->getForum()?->getUrl();
        }

        return $this->redirect($url);
    }

    /** @param array<string, mixed> $values */
    private function failed(Submission $result, array $values): ?Response
    {
        if ($this->request->getAcceptsJson()) {
            return $this->asJson(['success' => false, 'errors' => $result->errors, 'message' => $result->refusal]);
        }

        Craft::$app->getSession()->set(ForumController::DRAFT_KEY, [
            'errors' => $result->errors,
            'refusal' => $result->refusal,
            'values' => $values,
        ]);

        if ($result->refusal !== null) {
            Craft::$app->getSession()->setError($result->refusal);
        }

        $referrer = (string)$this->request->getReferrer();
        $site = \craft\helpers\UrlHelper::siteUrl();

        return $this->redirect(str_starts_with($referrer, $site) ? $referrer : $site);
    }

    /** @param array<string, mixed> $data */
    private function asSuccessOr(array $data, string $url): Response
    {
        if ($this->request->getAcceptsJson()) {
            return $this->asJson(['success' => true] + $data);
        }

        return $this->redirect($url !== '' ? $url : \craft\helpers\UrlHelper::siteUrl());
    }

    private function asFailureOr(string $message): Response
    {
        if ($this->request->getAcceptsJson()) {
            return $this->asJson(['success' => false, 'message' => $message])->setStatusCode(400);
        }

        Craft::$app->getSession()->setError($message);
        $referrer = (string)$this->request->getReferrer();
        $site = \craft\helpers\UrlHelper::siteUrl();

        return $this->redirect(str_starts_with($referrer, $site) ? $referrer : $site);
    }
}
