<?php

declare(strict_types=1);

namespace justinholtweb\reunion\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\Asset;
use craft\elements\User;
use craft\helpers\Assets as AssetsHelper;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use craft\web\UploadedFile;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\models\Edition;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\records\Table;
use Throwable;

/**
 * Attachments (Pro): files uploaded with a post, stored as Craft assets in a volume the site
 * chooses, linked to the post by a row.
 *
 * Checked before anything is stored: an extension allowlist (from which scriptable types are
 * removed whatever the setting says), a size cap, a count cap, and the file's sniffed MIME type
 * must agree with its extension — a `.jpg` that is really a PHP file is refused. Filenames are
 * re-made from the original's safe characters; the uploader's name for it is never a path.
 */
class Attachments extends Component
{
    public function isAvailable(): bool
    {
        $plugin = Plugin::getInstance();

        return Edition::allowsAttachments($plugin->isPro()) && $this->volume() !== null;
    }

    private function volume(): ?\craft\models\Volume
    {
        $uid = Plugin::getInstance()->getSettings()->attachmentVolumeUid;

        return $uid ? Craft::$app->getVolumes()->getVolumeByUid($uid) : null;
    }

    /**
     * Check files without storing anything.
     *
     * @param UploadedFile[] $files
     * @return string[] problems
     */
    public function validateFiles(array $files): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $allowed = $settings->getAttachmentExtensions();
        $errors = [];

        if (count($files) > $settings->attachmentMaxFiles) {
            $errors[] = Craft::t('reunion', 'Attach at most {n} files.', ['n' => $settings->attachmentMaxFiles]);
        }

        foreach ($files as $file) {
            $ext = strtolower(pathinfo((string)$file->name, PATHINFO_EXTENSION));

            if ($file->getHasError()) {
                $errors[] = Craft::t('reunion', '{name} did not upload.', ['name' => $file->name]);
            } elseif (!in_array($ext, $allowed, true)) {
                $errors[] = Craft::t('reunion', '{name}: that type of file isn’t allowed.', ['name' => $file->name]);
            } elseif ($file->size > $settings->attachmentMaxKb * 1024) {
                $errors[] = Craft::t('reunion', '{name} is larger than {kb} KB.', ['name' => $file->name, 'kb' => $settings->attachmentMaxKb]);
            } elseif (!$this->mimeAgrees((string)$file->tempName, $ext)) {
                $errors[] = Craft::t('reunion', '{name} isn’t what its name says it is.', ['name' => $file->name]);
            }
        }

        return $errors;
    }

    private function mimeAgrees(string $path, string $ext): bool
    {
        if (!is_file($path)) {
            return false;
        }

        $mime = (string)FileHelper::getMimeType($path, null, false);
        $expected = FileHelper::getMimeTypeByExtension('x.' . $ext);

        if ($mime === '' || $expected === null) {
            return false;
        }

        if ($mime === $expected) {
            return true;
        }

        // Plain-text-ish types sniff loosely; archives sometimes sniff as octet-stream.
        return (str_starts_with($expected, 'text/') && str_starts_with($mime, 'text/'))
            || ($ext === 'zip' && in_array($mime, ['application/zip', 'application/x-zip-compressed', 'application/octet-stream'], true));
    }

    /**
     * @param UploadedFile[] $files
     * @return Asset[] what was stored
     */
    public function attach(User $user, Post $post, array $files): array
    {
        $volume = $this->volume();

        if (!$this->isAvailable() || $volume === null || $files === [] || $this->validateFiles($files) !== []) {
            return [];
        }

        $folder = Craft::$app->getAssets()->getRootFolderByVolumeId((int)$volume->id);

        if ($folder === null) {
            return [];
        }

        $stored = [];

        foreach ($files as $file) {
            try {
                $tmp = AssetsHelper::tempFilePath(pathinfo((string)$file->name, PATHINFO_EXTENSION));
                copy((string)$file->tempName, $tmp);

                $asset = new Asset();
                $asset->tempFilePath = $tmp;
                $asset->setFilename(AssetsHelper::prepareAssetName((string)$file->name));
                $asset->newFolderId = (int)$folder->id;
                $asset->setVolumeId((int)$volume->id);
                $asset->uploaderId = (int)$user->id;
                $asset->avoidFilenameConflicts = true;
                $asset->setScenario(Asset::SCENARIO_CREATE);

                if (Craft::$app->getElements()->saveElement($asset)) {
                    Db::insert(Table::ATTACHMENTS, ['postId' => $post->id, 'assetId' => $asset->id]);
                    $stored[] = $asset;
                }
            } catch (Throwable $e) {
                Craft::warning('Reunion could not store an attachment: ' . $e->getMessage(), Plugin::LOG_CATEGORY);
            }
        }

        return $stored;
    }

    /**
     * @param Post[] $posts
     * @return array<int, Asset[]>
     */
    public function forPosts(array $posts): array
    {
        $ids = array_map(static fn(Post $p) => (int)$p->id, $posts);

        if ($ids === []) {
            return [];
        }

        $rows = (new Query())->select(['postId', 'assetId'])->from(Table::ATTACHMENTS)->where(['postId' => $ids])->all();

        if ($rows === []) {
            return [];
        }

        $assets = Asset::find()->id(array_column($rows, 'assetId'))->indexBy('id')->all();
        $out = [];

        foreach ($rows as $row) {
            if (isset($assets[$row['assetId']])) {
                $out[(int)$row['postId']][] = $assets[$row['assetId']];
            }
        }

        return $out;
    }
}
