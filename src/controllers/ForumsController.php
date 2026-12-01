<?php

declare(strict_types=1);

namespace justinholtweb\reunion\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\reunion\models\Forum;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\services\Access;
use RuntimeException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Forum configuration. Forums are project config, so saving needs `allowAdminChanges` as well as
 * the permission — on an environment where admin changes are off, the screens are read-only.
 */
class ForumsController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();
        $this->requirePermission(Access::PERMISSION_MANAGE_FORUMS);

        return true;
    }

    private function requireConfigChanges(): void
    {
        $this->requirePostRequest();

        if (!Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            throw new \yii\web\ForbiddenHttpException(Craft::t('reunion', 'Forums can’t be changed on this environment.'));
        }
    }

    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();

        return $this->renderTemplate('reunion/forums/_index', [
            'forums' => $plugin->forums->getAllForums(),
            'readOnly' => !Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
            'problems' => $this->request->getQueryParam('audit') ? $plugin->counters->audit() : null,
        ]);
    }

    public function actionEdit(?int $forumId = null, ?Forum $forum = null): Response
    {
        $plugin = Plugin::getInstance();

        if ($forum === null) {
            $forum = $forumId !== null ? $plugin->forums->getForumById($forumId) : new Forum();

            if ($forum === null) {
                throw new NotFoundHttpException();
            }
        }

        $parents = [['label' => Craft::t('reunion', 'None (top level)'), 'value' => '']];

        foreach ($plugin->forums->getAllForums() as $candidate) {
            if ($forum->id !== null && ($candidate->id === $forum->id || in_array($forum->id, $plugin->forums->getAncestorIds($candidate), true))) {
                continue;
            }

            $parents[] = ['label' => str_repeat('— ', $candidate->getDepth()) . $candidate->name, 'value' => $candidate->id];
        }

        return $this->renderTemplate('reunion/forums/_edit', [
            'forum' => $forum,
            'isNew' => $forum->id === null,
            'parents' => $parents,
            'restrictedAllowed' => $plugin->allows('restrictedForums'),
            'solvedAllowed' => $plugin->allows('solved'),
            'readOnly' => !Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requireConfigChanges();
        $plugin = Plugin::getInstance();
        $request = $this->request;
        $id = (int)$request->getBodyParam('forumId') ?: null;
        $forum = $id !== null ? $plugin->forums->getForumById($id) : new Forum();

        if ($forum === null) {
            throw new NotFoundHttpException();
        }

        $forum->name = trim((string)$request->getBodyParam('name', ''));
        $forum->handle = trim((string)$request->getBodyParam('handle', ''));
        $forum->slug = strtolower(trim((string)$request->getBodyParam('slug', '')));
        $forum->description = trim((string)$request->getBodyParam('description', '')) ?: null;
        $forum->type = (string)$request->getBodyParam('type', Forum::TYPE_FORUM);
        $forum->readAccess = (string)$request->getBodyParam('readAccess', Forum::READ_PUBLIC);
        $forum->postAccess = (string)$request->getBodyParam('postAccess', Forum::POST_MEMBERS);
        $forum->isClosed = (bool)$request->getBodyParam('isClosed');
        $forum->isQuestion = (bool)$request->getBodyParam('isQuestion');
        $forum->enabled = (bool)$request->getBodyParam('enabled', true);
        $forum->sortOrder = max(0, (int)$request->getBodyParam('sortOrder', $forum->sortOrder));
        $parentId = (int)$request->getBodyParam('parentId') ?: null;
        $forum->parentId = $parentId;
        $forum->parentUid = $parentId !== null ? $plugin->forums->getForumById($parentId)?->uid : null;

        // A forum that already holds topics cannot become a category.
        if ($forum->id !== null && $forum->type === Forum::TYPE_CATEGORY && $plugin->forums->countTopics((int)$forum->id) > 0) {
            $forum->addError('type', Craft::t('reunion', 'This forum has topics, so it can’t become a category.'));
        }

        if ($forum->hasErrors() || !$plugin->forums->saveForum($forum)) {
            return $this->asModelFailure($forum, Craft::t('reunion', 'Couldn’t save the forum.'), 'forum');
        }

        return $this->asModelSuccess($forum, Craft::t('reunion', 'Forum saved.'), 'forum', [], 'reunion/forums');
    }

    public function actionDelete(): Response
    {
        $this->requireConfigChanges();
        $plugin = Plugin::getInstance();
        $forum = $plugin->forums->getForumById((int)$this->request->getRequiredBodyParam('forumId'));

        if ($forum === null) {
            throw new NotFoundHttpException();
        }

        try {
            $plugin->forums->deleteForum($forum);
        } catch (RuntimeException $e) {
            return $this->asFailure($e->getMessage());
        }

        return $this->asSuccess(Craft::t('reunion', 'Forum deleted.'), [], 'reunion/forums');
    }

    public function actionReorder(): Response
    {
        $this->requireConfigChanges();
        $this->requireAcceptsJson();
        $ids = (array)$this->request->getRequiredBodyParam('ids');
        $forums = Plugin::getInstance()->forums;
        $uids = array_values(array_filter(array_map(static fn($id) => $forums->getForumById((int)$id)?->uid, $ids)));
        $forums->reorder($uids);

        return $this->asSuccess();
    }

    /** Rebuild every counter and pointer from source. */
    public function actionRecount(): Response
    {
        $this->requirePostRequest();
        $stats = Plugin::getInstance()->counters->recount();

        return $this->asSuccess(Craft::t('reunion', 'Recounted {topics} topics in {forums} forums; {fixed} topics were corrected.', [
            'topics' => $stats['topics'],
            'forums' => $stats['forums'],
            'fixed' => $stats['fixedTopics'],
        ]), $stats, 'reunion/forums');
    }
}
