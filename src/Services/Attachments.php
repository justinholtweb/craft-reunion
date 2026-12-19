<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Services;

use CraftCms\Cms\Asset\AssetUploadHandler;
use CraftCms\Cms\Asset\Data\AssetIngest;
use CraftCms\Cms\Asset\Data\Volume;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Enums\AssetIngestStatus;
use CraftCms\Cms\Filesystem\Data\UploadedFile as CraftUploadedFile;
use CraftCms\Cms\Support\Facades\Folders;
use CraftCms\Cms\Support\Facades\Path;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\Support\File;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Models\Edition;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Support\Db as ReunionDb;
use JustinHoltWeb\Reunion\Support\Table;
use RuntimeException;
use Throwable;

use function CraftCms\Cms\t;

/**
 * Attachments (Pro): files uploaded with a post, stored as Craft assets in a volume the site
 * chooses, linked to the post by a row.
 *
 * Checked before anything is stored: an extension allowlist (from which scriptable types are
 * removed whatever the setting says), a size cap, a count cap, and the file's sniffed MIME type
 * must agree with its extension — a `.jpg` that is really a PHP file is refused. Filenames are
 * re-made from the original's safe characters; the uploader's name for it is never a path.
 *
 * Craft 6 stores an upload the way its own upload endpoints do: the file is copied to a temporary
 * local disk and handed to `AssetUploadHandler::ingest()` with `sanitizeOnUpload` on (front-end
 * uploads are untrusted), which names, places and saves the asset.
 */
class Attachments
{
    public function isAvailable(): bool
    {
        return Edition::allowsAttachments(Reunion::getInstance()->isPro()) && $this->volume() !== null;
    }

    private function volume(): ?Volume
    {
        $uid = Reunion::getInstance()->getSettings()->attachmentVolumeUid;

        return $uid ? Volumes::getVolumeByUid($uid) : null;
    }

    /**
     * Check files without storing anything.
     *
     * @param  array<UploadedFile>  $files
     * @return list<string> problems
     */
    public function validateFiles(array $files): array
    {
        $settings = Reunion::getInstance()->getSettings();
        $allowed = $settings->getAttachmentExtensions();
        $errors = [];

        if (count($files) > $settings->attachmentMaxFiles) {
            $errors[] = t('Attach at most {n} files.', ['n' => $settings->attachmentMaxFiles], category: 'reunion');
        }

        foreach ($files as $file) {
            $name = $file->getClientOriginalName();
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

            if (! $file->isValid()) {
                $errors[] = t('{name} did not upload.', ['name' => $name], category: 'reunion');
            } elseif (! in_array($ext, $allowed, true)) {
                $errors[] = t('{name}: that type of file isn’t allowed.', ['name' => $name], category: 'reunion');
            } elseif ((int) $file->getSize() > $settings->attachmentMaxKb * 1024) {
                $errors[] = t('{name} is larger than {kb} KB.', ['name' => $name, 'kb' => $settings->attachmentMaxKb], category: 'reunion');
            } elseif (! $this->mimeAgrees($file->getPathname(), $ext)) {
                $errors[] = t('{name} isn’t what its name says it is.', ['name' => $name], category: 'reunion');
            }
        }

        return $errors;
    }

    private function mimeAgrees(string $path, string $ext): bool
    {
        if (! is_file($path)) {
            return false;
        }

        // Sniffed from the bytes only; the temp file's own name says nothing.
        $mime = (string) File::getMimeType($path, false);
        $expected = File::getMimeTypeByExtension('x.'.$ext);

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
     * @param  array<UploadedFile>  $files
     * @return list<Asset> what was stored
     */
    public function attach(User $user, Post $post, array $files): array
    {
        $volume = $this->volume();

        if (! $this->isAvailable() || $volume === null || $files === [] || $this->validateFiles($files) !== []) {
            return [];
        }

        $folder = Folders::getRootFolderByVolumeId((int) $volume->id);

        if ($folder === null) {
            return [];
        }

        $disk = Storage::build(['driver' => 'local', 'root' => Path::temp()]);

        if (! $disk instanceof FilesystemAdapter) {
            return [];
        }

        $stored = [];

        foreach ($files as $file) {
            $path = File::uniqueName('reunion-upload');

            try {
                if (! copy($file->getPathname(), $disk->path($path))) {
                    throw new RuntimeException('Could not copy the upload to the temporary folder.');
                }

                $upload = new CraftUploadedFile($disk, $path, $file->getClientOriginalName());

                $result = app(AssetUploadHandler::class)->ingest(new AssetIngest(
                    source: $upload,
                    filename: $file->getClientOriginalName(),
                    mimeType: $upload->mimeType(),
                    folder: $folder,
                    sanitizeOnUpload: true,
                    uploaderId: (int) $user->id,
                ));

                if ($result->status === AssetIngestStatus::Saved && $result->asset->id !== null) {
                    ReunionDb::insertOrIgnore(Table::ATTACHMENTS, ['postId' => $post->id, 'assetId' => $result->asset->id]);
                    $stored[] = $result->asset;
                } else {
                    Log::warning('Reunion could not store an attachment: '.implode(' ', $result->asset->errors()->all()));
                }
            } catch (Throwable $e) {
                Log::warning('Reunion could not store an attachment: '.$e->getMessage());
            } finally {
                $disk->delete($path);
            }
        }

        return $stored;
    }

    /**
     * @param  array<Post>  $posts
     * @return array<int, list<Asset>>
     */
    public function forPosts(array $posts): array
    {
        $ids = array_values(array_map(static fn (Post $p) => (int) $p->id, $posts));

        if ($ids === []) {
            return [];
        }

        $rows = DB::table(Table::ATTACHMENTS)->select(['postId', 'assetId'])->whereIn('postId', $ids)->get();

        if ($rows->isEmpty()) {
            return [];
        }

        /** @var array<int, Asset> $assets */
        $assets = Asset::find()->id($rows->pluck('assetId')->map(static fn ($id) => (int) $id)->all())->indexBy('id')->all();
        $out = [];

        foreach ($rows as $row) {
            if (isset($assets[(int) $row->assetId])) {
                $out[(int) $row->postId][] = $assets[(int) $row->assetId];
            }
        }

        return $out;
    }
}
